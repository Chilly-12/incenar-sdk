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

## Windows setup (tests and publishing)

The client has no dependencies, so the plain Ruby package is enough, with no DevKit. In an **Administrator** PowerShell:

```powershell
winget install RubyInstallerTeam.Ruby.3.3
```

Exit code 5 ("You cancelled the installation") means the installer's elevation prompt was dismissed or the shell is not elevated. Reopen PowerShell with Run as administrator and accept the prompt. Then open a new terminal and check with `ruby -v`.

