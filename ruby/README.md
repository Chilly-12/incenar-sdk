# incenar

Dependency-free Ruby client for the InceNar API (Ruby 3.0+).

```ruby
require "incenar"

api = InceNar::Client.new(api_key: ENV["INCENAR_KEY"])
api.each_book(category: "fiction") { |book| puts book["title"] }
eur = api.convert(10, to: "EUR")            # `from` defaults to the platform base currency

begin
  api.key_info
rescue InceNar::RateLimitError => e
  puts "resets #{e.reset_at}"
end

event = InceNar::Webhook.verify(request.body.read, request.headers["X-Webhook-Signature"], ENV["WEBHOOK_SECRET"])
```

Retries, rate-limit handling and webhook safety match the JavaScript SDK. Test: `ruby test/test_sdk.rb`.
