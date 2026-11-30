Gem::Specification.new do |s|
  s.name        = "incenar"
  s.version     = "0.2.0"
  s.summary     = "Official Ruby client for the InceNar API."
  s.description = "Dependency-free Ruby client for the InceNar API: retries with backoff, rate limit handling, pagination and webhook verification."
  s.authors     = ["InceNar"]
  s.license     = "MIT"
  s.required_ruby_version = ">= 3.0"
  s.files       = Dir["lib/**/*.rb", "README.md"]
  s.require_paths = ["lib"]
end
