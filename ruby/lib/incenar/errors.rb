# frozen_string_literal: true

module InceNar
  class Error < StandardError
    attr_reader :status, :code, :retry_after, :reset_at, :rate_limit

    def initialize(message, status: 0, code: "error", retry_after: nil, reset_at: nil, rate_limit: nil)
      super(message)
      @status = status
      @code = code
      @retry_after = retry_after
      @reset_at = reset_at
      @rate_limit = rate_limit
    end

    def self.for_response(status, body, headers, rate_limit)
      b = body.is_a?(Hash) ? body : {}
      message = if b["message"].is_a?(String) && !b["message"].empty? then b["message"]
                elsif b["error"].is_a?(String) then b["error"]
                else "Request failed (#{status})"
                end
      ra = Float(headers["retry-after"], exception: false)
      klass = { 401 => AuthenticationError, 403 => PermissionError, 404 => NotFoundError,
                400 => ValidationError, 422 => ValidationError, 429 => RateLimitError }.fetch(status, Error)
      klass.new(message, status: status, code: b["error"].is_a?(String) ? b["error"] : "error",
                         retry_after: ra && ra >= 0 ? ra : nil,
                         reset_at: b["resetAt"].is_a?(String) ? b["resetAt"] : nil, rate_limit: rate_limit)
    end
  end

  class AuthenticationError < Error; end
  class PermissionError < Error; end
  class NotFoundError < Error; end
  class ValidationError < Error; end
  class RateLimitError < Error; end
  class NetworkError < Error; end
end
