export interface ClientOptions {
  apiKey?: string;
  baseUrl?: string;
  timeoutMs?: number;
  maxRetries?: number;
  maxRetryAfterSeconds?: number;
  fetch?: typeof fetch;
}
export interface RateLimit { limit: number; remaining: number; resetAt: string | null }
export interface Author { id: string; name: string; imageUrl: string | null; bio?: string | null }
export interface Book {
  id: string; title: string; description: string; price: number; originalPrice: number | null; currency: string;
  language: string; categories: string[]; tags: string[]; rating: number; reviewCount: number; salesCount: number;
  coverUrl: string | null; badges: { featured: boolean; topSeller: boolean };
  publishing: { mode: string; chapterCount: number; publishedAt: string };
  author: Author; links: Record<string, string | null>;
  contentPreview?: string; authorNote?: string | null;
}
export interface BooksParams {
  page?: number; limit?: number; category?: string; language?: string; minPrice?: number | string; maxPrice?: number | string;
  q?: string; sort?: 'published_at' | 'rating' | 'sales_count' | 'price' | 'created_at'; order?: 'asc' | 'desc';
}
export interface ListMeta { page: number; limit: number; maxLimit: number; total: number; totalPages: number; hasMore: boolean }
export interface Rates { rates: Record<string, number>; timestamp: number; source: string; confidence: string; cached: boolean; age?: number }
export interface Conversion { original: { amount: number; currency: string }; converted: { amount: number; currency: string }; rate: number; timestamp: number; confidence: string }
export interface ApiMeta {
  currencies: number; rateSources: number; ratesCacheSeconds: number; booksMaxPerRequest: number;
  tiers: Record<string, { daily: number; monthly: number; booksPerRequest: number }>;
  measured: { uptimePercent: number; p50Ms: number; p95Ms: number; windowDays: number } | null;
}

export class InceNar {
  constructor(options?: ClientOptions);
  rateLimit: RateLimit | null;
  books: {
    list(params?: BooksParams): Promise<{ data: Book[]; meta: ListMeta }>;
    get(id: string): Promise<{ data: Book }>;
    iterate(params?: BooksParams): AsyncGenerator<Book>;
  };
  authors: { get(id: string): Promise<{ data: unknown }> };
  reader: { embed(args: { bookId: string; domain?: string }): Promise<{ data: unknown }> };
  rates: { get(): Promise<Rates>; /** `from` defaults to the platform base currency (see meta.get().baseCurrency). */ convert(args: { amount: number; from?: string; to: string }): Promise<Conversion> };
  meta: { get(): Promise<ApiMeta> };
  keys: { me(): Promise<{ data: unknown }> };
  webhooks: { trigger(args: { event: string; data?: unknown }): Promise<{ success: boolean; message: string }> };
}

export class InceNarError extends Error {
  status: number; code: string; retryAfter: number | null; resetAt: string | null; rateLimit: RateLimit | null;
}
export class AuthenticationError extends InceNarError {}
export class PermissionError extends InceNarError {}
export class NotFoundError extends InceNarError {}
export class ValidationError extends InceNarError {}
export class RateLimitError extends InceNarError {}
export class NetworkError extends InceNarError {}
