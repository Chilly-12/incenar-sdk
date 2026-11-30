# frozen_string_literal: true

require "minitest/autorun"
require "socket"
require "json"
require "uri"
require "openssl"
require_relative "../lib/incenar"

KEY = "ink_dev_testkey123"
ID = "11111111-1111-4111-8111-111111111111"

# Tiny sequential HTTP mock mirroring the real API's shapes, headers and error bodies.
class Mock
  attr_reader :hits, :seen, :last_convert, :port

  def initialize
    @server = TCPServer.new("127.0.0.1", 0)
    @port = @server.addr[1]
    @hits = Hash.new(0)
    @seen = []
    @thread = Thread.new { loop { handle(@server.accept) } }
  end

  def url = "http://127.0.0.1:#{@port}"
  def stop = (@thread.kill; @server.close)

  private

  def book(n) = { id: ID, title: "Book #{n}", price: 4.5, currency: "BASE" }
  RL = { "X-RateLimit-Limit" => "100", "X-RateLimit-Remaining" => "97", "X-RateLimit-Reset" => "2026-11-25T00:00:00.000Z" }.freeze

  def handle(c)
    line = c.gets or return c.close
    method, target = line.split
    h = {}
    while (l = c.gets) && l.strip != ""
      k, v = l.split(":", 2)
      h[k.strip.downcase] = v.strip
    end
    body = h["content-length"] ? c.read(h["content-length"].to_i) : ""
    u = URI.parse(target)
    q = URI.decode_www_form(u.query.to_s).to_h
    auth = h["authorization"].to_s
    @seen << { method: method, path: u.path, auth: auth, ua: h["user-agent"] }
    send_json = lambda do |st, b, extra = {}|
      payload = JSON.generate(b)
      out = +"HTTP/1.1 #{st} X\r\nContent-Type: application/json\r\nConnection: close\r\nContent-Length: #{payload.bytesize}\r\n"
      extra.each { |k, v| out << "#{k}: #{v}\r\n" }
      c.write(out + "\r\n" + payload)
      c.close
    end
    route(method, u.path, q, auth, body, send_json)
  rescue IOError, SystemCallError
    nil
  end

  def route(method, path, q, auth, body, send)
    return send.call(200, { baseCurrency: "BASE", currencies: 27, measured: nil }) if path == "/v1/meta"
    if path == "/v1/rates" && method == "GET"
      return send.call(503, { error: "Service Unavailable", message: "Exchange rate service temporarily unavailable" }, { "Retry-After" => "0" }) if (@hits[:rates] += 1) == 1

      return send.call(200, { base: "USD", rates: { USD: 1, EUR: 0.9 }, timestamp: 1, confidence: "high" })
    end
    if path == "/v1/rates" && method == "POST"
      j = JSON.parse(body)
      @last_convert = j
      return send.call(400, { error: "Bad Request", message: "Provide a positive amount and valid 3-letter currency codes." }) unless j["to"]

      return send.call(200, { original: { amount: j["amount"], currency: j["from"] || "BASE" }, converted: { amount: j["amount"] * 0.9, currency: j["to"] }, rate: 0.9 })
    end
    return send.call(401, { error: "Unauthorized", message: "Missing API key. Format: Bearer ink_xxx" }) unless auth.start_with?("Bearer ")

    key = auth[7..]
    return send.call(401, { error: "Unauthorized", message: "API key revoked" }) if key == "ink_dev_revoked"
    return send.call(429, { error: "Too Many Requests", message: "Quota exceeded", resetAt: "2026-11-25T00:00:00.000Z" }, { "Retry-After" => "3600" }) if key == "ink_dev_quota"
    return send.call(429, { error: "Too Many Requests", message: "Quota exceeded" }, { "Retry-After" => "0" }) if key == "ink_dev_burst" && (@hits[:burst] += 1) == 1

    if path == "/v1/books"
      return send.call(400, { error: "Bad Request", message: "One or more query parameters are invalid." }) if q["q"] == "bad"

      p = (q["page"] || 1).to_i
      return send.call(200, { data: [book(p * 2 - 1), book(p * 2)], meta: { page: p, limit: 2, hasMore: p < 3 } }, RL)
    end
    return send.call(200, { data: book(1) }, RL) if path == "/v1/books/#{ID}"
    return send.call(404, { error: "Not Found", message: "Resource not found." }, RL) if path.start_with?("/v1/books/")
    return send.call(200, { data: { id: "k", tier: "basic" } }, RL) if path == "/v1/keys/me"
    if path == "/v1/webhooks"
      @hits[:webhook] += 1
      return send.call(503, { error: "Service Unavailable" }) if JSON.parse(body)["event"] == "boom"

      return send.call(200, { success: true, message: "Webhook triggered" }, RL)
    end
    send.call(404, { error: "Not Found", message: "Resource not found." })
  end
end

class SdkTest < Minitest::Test
  MOCK = Mock.new
  Minitest.after_run { MOCK.stop }

  def client(**o)
    @slept = []
    InceNar::Client.new(**{ api_key: KEY, base_url: MOCK.url, sleeper: ->(s) { @slept << s } }.merge(o))
  end

  def test_rejects_bad_construction
    assert_raises(ArgumentError) { InceNar::Client.new(api_key: "nope") }
    e = assert_raises(ArgumentError) { InceNar::Client.new(api_key: KEY, base_url: "http://api.example.com") }
    assert_match(/https/, e.message)
  end

  def test_sends_bearer_key_and_user_agent_and_records_rate_limit
    c = client
    assert_equal ID, c.get_book(ID)["data"]["id"]
    seen = MOCK.seen.last
    assert_equal "Bearer #{KEY}", seen[:auth]
    assert_match(%r{\Aincenar-ruby/}, seen[:ua])
    assert_equal({ limit: 100, remaining: 97, reset_at: "2026-11-25T00:00:00.000Z" }, c.rate_limit)
  end

  def test_each_book_walks_every_page
    titles = client.each_book(limit: 2).map { |b| b["title"] }
    assert_equal ["Book 1", "Book 2", "Book 3", "Book 4", "Book 5", "Book 6"], titles
  end

  def test_maps_errors
    e = assert_raises(InceNar::ValidationError) { client.list_books(q: "bad") }
    assert_equal 400, e.status
    assert_raises(InceNar::NotFoundError) { client.get_book("22222222-2222-4222-8222-222222222222") }
    e = assert_raises(InceNar::AuthenticationError) { client(api_key: "ink_dev_revoked").key_info }
    assert_equal "API key revoked", e.message
    assert_raises(ArgumentError) { client.get_book("not-an-id") }
  end

  def test_daily_quota_429_is_raised_not_waited_out
    c = client(api_key: "ink_dev_quota")
    e = assert_raises(InceNar::RateLimitError) { c.key_info }
    assert_equal 3600.0, e.retry_after
    assert_equal "2026-11-25T00:00:00.000Z", e.reset_at
    assert_empty @slept
  end

  def test_short_429_and_503_are_retried_for_get
    assert_equal "k", client(api_key: "ink_dev_burst").key_info["data"]["id"]
    assert_equal 0.9, client.rates["rates"]["EUR"]
  end

  def test_convert_omits_from_by_default_sends_it_when_given_and_validates
    assert_equal "EUR", client.convert(10, to: "EUR")["converted"]["currency"]
    refute MOCK.last_convert.key?("from")
    assert_equal "GBP", client.convert(10, to: "EUR", from: "GBP")["original"]["currency"]
    assert_raises(ArgumentError) { client.convert(-1, to: "EUR") }
  end

  def test_trigger_webhook_is_never_retried
    before = MOCK.hits[:webhook]
    e = assert_raises(InceNar::Error) { client.trigger_webhook("boom") }
    assert_equal 503, e.status
    assert_equal 1, MOCK.hits[:webhook] - before
  end

  def test_unauthenticated_calls_work_without_a_key_and_authed_calls_refuse
    c = InceNar::Client.new(base_url: MOCK.url)
    assert_equal "BASE", c.meta["baseCurrency"]
    assert_raises(ArgumentError) { c.list_books }
  end

  def test_network_failure_surfaces_a_short_error_and_retries_get
    c = InceNar::Client.new(base_url: "http://127.0.0.1:1", max_retries: 1, sleeper: ->(s) { (@slept ||= []) << s })
    @slept = []
    e = assert_raises(InceNar::NetworkError) { c.meta }
    assert_equal "Could not reach the API", e.message
    assert_equal 1, @slept.size
  end

  def test_webhook_verify
    secret = "s3cret"
    body = JSON.generate({ event: "book.published", timestamp: (Time.now.to_f * 1000).to_i, data: { id: 1 } })
    sig = "sha256=" + OpenSSL::HMAC.hexdigest("SHA256", secret, body)
    assert_equal "book.published", InceNar::Webhook.verify(body, sig, secret)["event"]
    assert_raises(ArgumentError) { InceNar::Webhook.verify(body, "sha256=#{'0' * 64}", secret) }
    assert_raises(ArgumentError) { InceNar::Webhook.verify(body + " ", sig, secret) }
    assert_raises(ArgumentError) { InceNar::Webhook.verify(body, nil, secret) }
    old = JSON.generate({ event: "x", timestamp: 1000 })
    osig = "sha256=" + OpenSSL::HMAC.hexdigest("SHA256", secret, old)
    assert_raises(ArgumentError) { InceNar::Webhook.verify(old, osig, secret) }
    assert_equal "x", InceNar::Webhook.verify(old, osig, secret, tolerance: 0)["event"]
  end
end
