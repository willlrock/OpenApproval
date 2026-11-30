/**
 * JSON requests outside Inertia forms (draft autosave, uploads, imports).
 * Builds the same-origin request with Laravel's XSRF cookie and JSON or
 * FormData body; each caller keeps its own error messages and conflict
 * handling. Network failures are thrown as is; `data` is null when the
 * response body is not JSON (an expired session redirects to HTML).
 */
export function xsrfToken(): string {
    return decodeURIComponent(
        document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/)?.[1] ?? '',
    );
}

export async function sendJson(
    url: string,
    method: string,
    body?: unknown,
): Promise<{ response: Response; data: any }> {
    const form = body instanceof FormData;
    const response = await fetch(url, {
        method,
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'X-XSRF-TOKEN': xsrfToken(),
            ...(form || body === undefined
                ? {}
                : { 'Content-Type': 'application/json' }),
        },
        body:
            body === undefined
                ? undefined
                : form
                  ? (body as FormData)
                  : JSON.stringify(body),
    });
    const data = await response.json().catch(() => null);

    return { response, data };
}
