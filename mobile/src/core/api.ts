import type { Row, Session, SendError } from './types';
export function normalizeEndpoint(value: string, allowHttp = false): string {
  let url: URL;
  try { url = new URL(value.trim()); }
  catch { throw new Error('Введите полный HTTPS-адрес своего портала'); }
  if (url.protocol !== 'https:' && !(allowHttp && url.protocol === 'http:')) throw new Error('Укажите адрес с HTTPS');
  if (url.username || url.password || url.hash) throw new Error('Укажите адрес портала без пароля и фрагмента');
  url.search = '';
  if (/\/(?:index|demo|control)\.php$/.test(url.pathname))url.pathname=url.pathname.replace(/\/[^/]+\.php$/,'/demo-api.php');
  if (!url.pathname.endsWith('.php')) url.pathname = url.pathname.replace(/\/$/, '') + '/demo-api.php';
  return url.toString();
}
/** The hosting loader supplies the mount directory via <base>, including on pretty demo URLs. */
export function browserEndpoint(pageHref: string, baseHref: string) {
  const page = new URL(pageHref);
  const mount = new URL('.', baseHref);
  if (mount.origin !== page.origin) throw new Error('Портал должен находиться на адресе открытой страницы');
  const local = ['localhost','127.0.0.1','[::1]'].includes(page.hostname);
  return normalizeEndpoint(mount.href, local);
}

export function sessionForEndpoint(raw: string | null, endpoint: string, legacyEndpoint?: string | null): Session | null {
  if (!raw) return null;
  try {
    const saved=JSON.parse(raw) as Session & {portal_endpoint?:string};
    if ((saved.portal_endpoint ?? legacyEndpoint) !== endpoint) return null;
    if (!saved.access_token || !saved.refresh_token || !saved.user?.id) return null;
    return saved;
  } catch { return null; }
}

export class ApiError extends Error implements SendError { constructor(public status: number, public code: string, message: string) { super(message); } }
export class Api {
  session: Session | null = null;
  csrf = '';
  private refreshing: Promise<void> | null = null;
  constructor(public endpoint: string, private native: boolean, private save: (session: Session | null) => Promise<void>) {}
  async request(path: string, method = 'GET', body?: Row | FormData, replay = true): Promise<Row> {
    if (!this.native && !this.csrf && method !== 'GET') this.csrf = String((await this.request('/v1/csrf')).csrf ?? '');
    const controller = new AbortController(); const timeout = setTimeout(() => controller.abort(), body instanceof FormData ? 45000 : 20000);
    const headers: Record<string,string> = { Accept: 'application/json', 'X-Choppro-Client': this.native ? 'native' : 'web' };
    if (this.session) {
      headers.Authorization = 'Bearer ' + this.session.access_token;
      if (this.native) headers['X-Choppro-Authorization'] = headers.Authorization;
    }
    if (this.csrf) headers['X-CSRF-Token'] = this.csrf;
    if (body && !(body instanceof FormData)) headers['Content-Type'] = 'application/json';
    let response: Response;
    const split = path.indexOf('?');
    const params = new URLSearchParams(split < 0 ? '' : path.slice(split + 1));
    params.set('space', 'mobile');
    params.set('path', split < 0 ? path : path.slice(0, split));
    try { response = await fetch(this.endpoint + '?' + params.toString(), { method, headers, redirect:'error', ...(!this.native ? {mode:'same-origin' as const} : {}), credentials: this.native ? 'omit' : 'include', body: body ? body instanceof FormData ? body : JSON.stringify(body) : undefined, signal: controller.signal }); }
    catch { throw new ApiError(0,'NETWORK',controller.signal.aborted?'Портал долго не отвечает. Попробуйте ещё раз.':'Не удалось связаться с порталом. Проверьте интернет и адрес сервера.'); }
    finally { clearTimeout(timeout); }
    const data = await response.json().catch(() => { throw new ApiError(response.status,'INVALID_RESPONSE','Портал вернул некорректный ответ. Проверьте адрес сервера.'); }) as Row;
    if (response.status === 401 && this.session && replay && path !== '/v1/auth/refresh') {
      await this.refresh(); return this.request(path, method, body, false);
    }
    if (!response.ok) throw new ApiError(response.status, String(data.code ?? 'ERROR'), String(data.message ?? 'Не удалось выполнить действие'));
    return data;
  }
  async use(session: Session): Promise<void> {
    if (!session?.access_token || !session.refresh_token || !session.user?.id) throw new ApiError(502,'INVALID_SESSION','Не удалось подтвердить вход. Запросите новый код.');
    this.session = session; this.csrf = session.csrf ?? ''; await this.save(session);
  }
  async refresh(): Promise<void> {
    if (this.refreshing) return this.refreshing;
    this.refreshing = (async () => {
      const current = this.session;
      if (!current) throw new ApiError(401,'AUTH_REQUIRED','Войдите в систему');
      try { await this.use(await this.request('/v1/auth/refresh','POST',{ refresh_token: current.refresh_token },false) as Session); }
      catch (error) { if ((error as SendError).status === 401) { this.session = null; await this.save(null); } throw error; }
    })().finally(() => { this.refreshing = null; });
    return this.refreshing;
  }
}
