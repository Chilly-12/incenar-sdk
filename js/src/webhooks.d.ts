export function verifyWebhook(
  rawBody: string | Buffer,
  signatureHeader: string | null | undefined,
  secret: string,
  options?: { toleranceMs?: number; now?: number },
): { event: string; timestamp: number; data: unknown };
