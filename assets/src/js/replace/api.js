/**
 * Requests to the REST routes of the plugin.
 */
const cfg = window.nkmrReplace || { i18n: {} };

export const t = (key, ...values) => {
  let text = cfg.i18n[key] || key;

  values.forEach((value, index) => {
    text = text.replace(`%${index + 1}$s`, value).replace('%s', value);
  });

  return text;
};

export const settings = cfg;

const message = (data) => (data && typeof data.message === 'string' && data.message) || '';

/**
 * Sends a request.
 *
 * @param {string} path   Path after the namespace.
 * @param {string} method HTTP method.
 * @param {Object} body   Data.
 * @return {Promise<Object>} Answer.
 */
export async function request(path, method = 'GET', body = undefined) {
  let response;

  try {
    response = await fetch(cfg.rest + path, {
      method,
      credentials: 'same-origin',
      cache: 'no-store',
      headers: { 'X-WP-Nonce': cfg.nonce, 'Content-Type': 'application/json' },
      body: body ? JSON.stringify(body) : undefined,
    });
  } catch {
    throw Object.assign(new Error(t('network')), { retry: true });
  }

  const data = await response.json().catch(() => null);

  if (!response.ok || !data) {
    throw Object.assign(new Error(message(data) || t('serverError')), {
      // A crashed or overloaded server: the work itself can go on.
      retry: response.status >= 500 || response.status === 429,
    });
  }

  return data;
}

/**
 * Uploads a file. fetch() cannot report the progress of an upload.
 *
 * @param {string}                  path       Path after the namespace.
 * @param {File}                    file       File.
 * @param {(share: number) => void} onProgress Gets a number from 0 to 1.
 * @return {{promise: Promise<Object>, abort: () => void}} Upload.
 */
export function upload(path, file, onProgress) {
  const xhr = new XMLHttpRequest();

  const promise = new Promise((resolve, reject) => {
    const data = new FormData();
    data.append('file', file, file.name);

    xhr.upload.addEventListener('progress', (event) => {
      if (event.lengthComputable) {
        onProgress(event.loaded / event.total);
      }
    });

    xhr.addEventListener('load', () => {
      let answer = null;

      try {
        answer = JSON.parse(xhr.responseText);
      } catch {
        // Not JSON: an error page of the server.
      }

      if (xhr.status >= 200 && xhr.status < 300 && answer) {
        resolve(answer);
      } else {
        reject(new Error(message(answer) || t(xhr.status === 413 ? 'tooLarge' : 'serverError')));
      }
    });

    xhr.addEventListener('error', () => reject(new Error(t('network'))));
    xhr.addEventListener('abort', () => reject(Object.assign(new Error(''), { aborted: true })));

    xhr.open('POST', cfg.rest + path);
    xhr.setRequestHeader('X-WP-Nonce', cfg.nonce);
    xhr.send(data);
  });

  return { promise, abort: () => xhr.abort() };
}
