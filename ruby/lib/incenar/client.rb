# frozen_string_literal: true

require "net/http"
require "uri"
require "json"
require "openssl"

module InceNar
  class Client
    DEFAULT_BASE_URL = "https://api.incenar.com"
    KEY_RE = /\Aink_[A-Za-z0-9_\-]+\z/
    UUID_RE = /\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i
    LOCAL = %w[localhost 127.0.0.1 [::1] ::1].freeze

    # Rate-limit headers from the most recent response that had them: { limit:, remaining:, reset_at: }.
    attr_reader :rate_limit

    # api_key is optional: meta, rates and webhook verification need none.
    def initialize(api_key: nil, base_url: DEFAULT_BASE_URL, timeout: 15.0, max_retries: 3, max_retry_after: 30.0, sleeper: nil)
      raise ArgumentError, "api_key must look like ink_..." unless api_key.nil? || (api_key.is_a?(String) && KEY_RE.match?(api_key))

      u = URI.parse(base_url)
      raise ArgumentError, "base_url must use https" unless u.scheme == "https" || (u.scheme == "http" && LOCAL.include?(u.host))

      @base = "#{u.scheme}://#{u.host}#{u.port == u.default_port ? '' : ":#{u.port}"}#{u.path.sub(%r{/+\z}, '').sub(%r{/v1\z}, '')}"
      @key = api_key
      @timeout = timeout.to_f
      @retries = [[max_retries.to_i, 0].max, 6].min
      @max_retry_after = max_retry_after.to_f
      @sleeper = sleeper
      @rate_limit = nil
    end

    def list_books(params = {})
      request(:get, "/v1/books#{query(params)}", auth: true)
    end

    def get_book(id)
      request(:get, "/v1/books/#{check_id('id', id)}", auth: true)
    end

    # Walks every page; stops when the API says there is no more. Returns an Enumerator without a block.
    def each_book(params = {})
      return enum_for(:each_book, params) unless block_given?

      params = params.dup
      page = [params.delete(:page).to_i, 1].max
      loop do
        res = list_books(params.merge(page: page))
        (res["data"] || []).each { |b| yield b }
        break unless res.dig("meta", "hasMore")

        page += 1
      end
    end

    def get_author(id)
      request(:get, "/v1/authors/#{check_id('id', id)}", auth: true)
    end

    def embed(book_id, domain: nil)
      request(:get, "/v1/reader/embed#{query(bookId: check_id('book_id', book_id), domain: domain)}", auth: true)
    end

    def rates
      request(:get, "/v1/rates")
    end

    # from defaults to the platform base currency (see meta["baseCurrency"]).
    def convert(amount, to:, from: nil)
      raise ArgumentError, "amount must be a positive number" unless amount.is_a?(Numeric) && amount.to_f.finite? && amount.positive?
      raise ArgumentError, "to is required" unless to.is_a?(String) && !to.empty?

      body = { amount: amount, to: to }
      body[:from] = from if from && !from.empty?
      request(:post, "/v1/rates", body: body, idempotent: true)
    end

    def meta
      request(:get, "/v1/meta")
    end

    def key_info
      request(:get, "/v1/keys/me", auth: true)
    end

    # Sends a test event to your registered endpoints. Never retried: it would deliver twice.
    def trigger_webhook(event, data = nil)
      raise ArgumentError, "event is required" unless event.is_a?(String) && !event.empty?

      request(:post, "/v1/webhooks", auth: true, body: { event: event, data: data })
    end

    private

    def request(method, path, auth: false, body: nil, idempotent: nil)
      raise ArgumentError, "This call needs an api_key" if auth && @key.nil?

      idem = idempotent.nil? ? method == :get : idempotent
      attempt = 0
      loop do
        begin
          status, headers, raw = perform(method, path, auth, body)
        rescue Net::OpenTimeout, Net::ReadTimeout, Timeout::Error => e
          failure = "Request timed out"
        rescue SocketError, SystemCallError, IOError, OpenSSL::SSL::SSLError, EOFError
          failure = "Could not reach the API"
        end

        if failure
          if idem && attempt < @retries
            pause(backoff(attempt))
            attempt += 1
            failure = nil
            next
          end
          raise NetworkError.new(failure)
        end

        rl = read_rate_limit(headers)
        @rate_limit = rl if rl
        decoded = begin
          JSON.parse(raw)
        rescue JSON::ParserError
          nil
        end

        return(decoded.is_a?(Hash) ? decoded : raise(Error.new("Invalid response from the API", status: status))) if status.between?(200, 299)

        err = Error.for_response(status, decoded, headers, rl)
        retryable = [502, 503, 504].include?(status) || (status == 429 && err.retry_after && err.retry_after <= @max_retry_after)
        if retryable && idem && attempt < @retries
          wait = err.retry_after || backoff(attempt)
          attempt += 1
          pause(wait)
          next
        end
        raise err
      end
    end

    def perform(method, path, auth, body)
      uri = URI.parse(@base + path)          # no redirects are followed: the key never leaves the host
      http = Net::HTTP.new(uri.host, uri.port)
      http.use_ssl = uri.scheme == "https"
      http.open_timeout = [@timeout, 10].min
      http.read_timeout = @timeout
      http.write_timeout = @timeout
      req = (method == :post ? Net::HTTP::Post : Net::HTTP::Get).new(uri.request_uri)
      req["Accept"] = "application/json"
      req["User-Agent"] = "incenar-ruby/#{InceNar::VERSION}"
      req["Authorization"] = "Bearer #{@key}" if auth
      unless body.nil?
        req["Content-Type"] = "application/json"
        req.body = JSON.generate(body)
      end
      res = http.start { |h| h.request(req) }
      headers = res.each_header.to_h { |k, v| [k.downcase, v] }
      [res.code.to_i, headers, res.body.to_s]
    end

    def read_rate_limit(h)
      limit = Integer(h["x-ratelimit-limit"], exception: false)
      remaining = Integer(h["x-ratelimit-remaining"], exception: false)
      return nil if limit.nil? || remaining.nil?

      { limit: limit, remaining: remaining, reset_at: h["x-ratelimit-reset"] }
    end

    def backoff(attempt)
      base = [8.0, 0.25 * (2**attempt)].min
      base / 2 + rand * base / 2
    end

    def pause(seconds)
      @sleeper ? @sleeper.call(seconds) : sleep(seconds)
    end

    def check_id(name, v)
      raise ArgumentError, "#{name} must be a valid id" unless v.is_a?(String) && UUID_RE.match?(v)

      v
    end

    def query(params)
      clean = params.reject { |_, v| v.nil? || v == "" }
      clean.empty? ? "" : "?" + URI.encode_www_form(clean.transform_values(&:to_s))
    end
  end
end
