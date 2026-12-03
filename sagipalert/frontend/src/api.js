const csrf = async () => {
  const response = await fetch('/api/csrf', { credentials: 'include' });
  const data = await response.json();
  return data.token;
};

export async function api(path, options = {}) {
  const method = (options.method || 'GET').toUpperCase();
  const headers = new Headers(options.headers || {});
  if (!headers.has('Accept')) headers.set('Accept', 'application/json');

  let body = options.body;
  if (body && typeof body === 'object' && !(body instanceof FormData)) {
    headers.set('Content-Type', 'application/json');
    body = JSON.stringify(body);
  }

  if (!['GET', 'HEAD'].includes(method)) {
    headers.set('X-CSRF-Token', await csrf());
  }

  const response = await fetch(path, { ...options, method, headers, body, credentials: 'include' });
  const contentType = response.headers.get('content-type') || '';
  const data = contentType.includes('json') ? await response.json() : await response.text();
  if (!response.ok) throw new Error(typeof data === 'object' ? data.error || 'Request failed' : data || 'Request failed');
  return data;
}
