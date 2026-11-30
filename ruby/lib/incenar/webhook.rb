# frozen_string_literal: true

require "openssl"
require "json"

module InceNar
  module Webhook
    SIG = /\Asha256=([0-9a-f]{64})\z/i

    # Verifies an InceNar webhook. Pass the RAW request body exactly as received (request.body.read),
    # the X-Webhook-Signature header and your endpoint secret. Returns the parsed payload or raises ArgumentError.
    # tolerance (seconds) rejects old payloads using the payload's own timestamp (milliseconds); 0 skips the check.
    def self.verify(raw_body, signature_header, secret, tolerance: 300, now: Time.now.to_f)
      raise ArgumentError, "secret is required" unless secret.is_a?(String) && !secret.empty?
      raise ArgumentError, "raw_body must be the raw string, not parsed JSON" unless raw_body.is_a?(String)

      m = SIG.match(signature_header.to_s)
      raise ArgumentError, "Invalid webhook signature" unless m

      expected = OpenSSL::HMAC.hexdigest("SHA256", secret, raw_body)
      unless OpenSSL.fixed_length_secure_compare(expected, m[1].downcase)
        raise ArgumentError, "Invalid webhook signature"
      end

      payload = begin
        JSON.parse(raw_body)
      rescue JSON::ParserError
        raise ArgumentError, "Invalid webhook payload"
      end
      if tolerance.to_f > 0
        ts = payload.is_a?(Hash) ? payload["timestamp"] : nil
        raise ArgumentError, "Webhook timestamp outside tolerance" unless ts.is_a?(Numeric) && (now - ts / 1000.0).abs <= tolerance
      end
      payload
    end
  end
end
