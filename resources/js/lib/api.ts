/** خطأ موحّد لكل طلبات الـ API: رسالة عربية جاهزة للعرض، وأخطاء الحقول من Laravel (422). */
export class ApiError extends Error {
  readonly status: number;
  readonly fieldErrors: Record<string, string[]>;

  constructor(message: string, status = 0, fieldErrors: Record<string, string[]> = {}) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.fieldErrors = fieldErrors;
  }

  /** لا اتصال بالخادم (انقطاع الإنترنت أو الخادم متوقف). */
  get isOffline(): boolean {
    return this.status === 0;
  }

  get isUnauthenticated(): boolean {
    return this.status === 401;
  }

  /** أول رسالة لحقل معين، للعرض تحته. */
  field(name: string): string | undefined {
    return this.fieldErrors[name]?.[0];
  }
}

/** "192.168.1.5:8000/" ← "http://192.168.1.5:8000" بدون / ولا /api/v1 في النهاية. */
export function normalizeServerUrl(input: string): string {
  let url = input.trim();
  if (url === '') return url;
  if (!/^https?:\/\//i.test(url)) url = `http://${url}`;
  url = url.replace(/\/+$/, '');
  if (url.endsWith('/api/v1')) url = url.slice(0, -'/api/v1'.length);
  return url;
}

/** الموقع والـ API على نفس الخادم (مشروع Laravel واحد)، فالعنوان الافتراضي هو عنوان الصفحة نفسها. */
export const DEFAULT_SERVER_URL = normalizeServerUrl(import.meta.env.VITE_API_URL || window.location.origin);

type Query = Record<string, string | number | boolean | null | undefined>;

export interface ApiClient {
  get<T = Record<string, unknown>>(path: string, query?: Query): Promise<T>;
  post<T = Record<string, unknown>>(path: string, body?: unknown): Promise<T>;
  put<T = Record<string, unknown>>(path: string, body?: unknown): Promise<T>;
  patch<T = Record<string, unknown>>(path: string, body?: unknown): Promise<T>;
  delete<T = Record<string, unknown>>(path: string): Promise<T>;
  /** multipart/form-data (رفع صورة مثلاً). المتصفح يضع Content-Type بنفسه. */
  postForm<T = Record<string, unknown>>(path: string, form: FormData): Promise<T>;
  /** تنزيل ملف (PDF أو Excel): يعيد المحتوى واسم الملف من Content-Disposition. */
  download(path: string, query?: Query): Promise<{ blob: Blob; filename: string | null }>;
}

interface ClientOptions {
  serverUrl: string;
  token?: string;
  /** يُستدعى عند 401 (Token ملغى أو جهاز موقوف) لإنهاء الجلسة. */
  onUnauthenticated?: () => void;
  timeoutMs?: number;
}

export function createApi({ serverUrl, token, onUnauthenticated, timeoutMs = 30_000 }: ClientOptions): ApiClient {
  const base = `${normalizeServerUrl(serverUrl)}/api/v1`;

  async function send<T>(method: string, path: string, query?: Query, body?: unknown): Promise<T> {
    const url = new URL(base + path);
    for (const [key, value] of Object.entries(query ?? {})) {
      if (value !== null && value !== undefined) url.searchParams.set(key, String(value));
    }

    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), timeoutMs);

    let response: Response;
    try {
      const isForm = body instanceof FormData;
      response = await fetch(url, {
        method,
        signal: controller.signal,
        headers: {
          Accept: 'application/json',
          ...(body !== undefined && !isForm ? { 'Content-Type': 'application/json' } : {}),
          ...(token ? { Authorization: `Bearer ${token}` } : {}),
        },
        body: body === undefined ? undefined : isForm ? body : JSON.stringify(body),
      });
    } catch {
      throw new ApiError('تعذر الاتصال بالخادم. تحقق من الإنترنت أو عنوان الخادم.', 0);
    } finally {
      clearTimeout(timer);
    }

    const data: unknown = await response.json().catch(() => null);
    if (response.ok) return (data ?? {}) as T;

    const payload = (data ?? {}) as { message?: string; errors?: Record<string, string[]> };
    const error = new ApiError(messageFor(response.status, payload.message), response.status, payload.errors ?? {});
    if (error.isUnauthenticated) onUnauthenticated?.();
    throw error;
  }

  async function download(path: string, query?: Query): Promise<{ blob: Blob; filename: string | null }> {
    const url = new URL(base + path);
    for (const [key, value] of Object.entries(query ?? {})) {
      if (value !== null && value !== undefined) url.searchParams.set(key, String(value));
    }

    let response: Response;
    try {
      response = await fetch(url, {
        headers: { Accept: 'application/json', ...(token ? { Authorization: `Bearer ${token}` } : {}) },
      });
    } catch {
      throw new ApiError('تعذر الاتصال بالخادم. تحقق من الإنترنت أو عنوان الخادم.', 0);
    }

    if (!response.ok) {
      const payload = ((await response.json().catch(() => null)) ?? {}) as { message?: string; errors?: Record<string, string[]> };
      const error = new ApiError(messageFor(response.status, payload.message), response.status, payload.errors ?? {});
      if (error.isUnauthenticated) onUnauthenticated?.();
      throw error;
    }

    return { blob: await response.blob(), filename: filenameFrom(response.headers.get('Content-Disposition')) };
  }

  return {
    download,
    get: (path, query) => send('GET', path, query),
    post: (path, body) => send('POST', path, undefined, body ?? {}),
    put: (path, body) => send('PUT', path, undefined, body ?? {}),
    patch: (path, body) => send('PATCH', path, undefined, body ?? {}),
    delete: (path) => send('DELETE', path),
    postForm: (path, form) => send('POST', path, undefined, form),
  };
}

/** attachment; filename*=UTF-8''... أو filename="..." */
function filenameFrom(header: string | null): string | null {
  if (!header) return null;
  const star = /filename\*=UTF-8''([^;]+)/i.exec(header);
  if (star) {
    try {
      return decodeURIComponent(star[1].trim());
    } catch {
      // نكمل للاسم العادي
    }
  }
  const plain = /filename="?([^";]+)"?/i.exec(header);
  return plain ? plain[1].trim() : null;
}

function messageFor(status: number, serverMessage?: string): string {
  if (status === 401) return 'انتهت الجلسة. سجّل الدخول من جديد.';
  if (status === 403) return serverMessage || 'ليست لديك صلاحية لهذه العملية.';
  if (status === 404) return 'العنصر غير موجود.';
  if (status === 429) return 'محاولات كثيرة. انتظر قليلاً ثم أعد المحاولة.';
  if (status >= 500) return 'خطأ في الخادم. حاول لاحقاً.';
  return serverMessage || 'تعذر تنفيذ الطلب.';
}
