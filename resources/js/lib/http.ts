/** Reads the CSRF token Laravel stores in a cookie, so a plain fetch can post like Inertia does. */
function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

export type JsonResult<T> =
    | { ok: true; data: T }
    | { ok: false; status: number; message: string };

/** Posts JSON and returns the parsed answer, or the first validation message when the server refuses it. */
export async function postJson<T>(
    url: string,
    body: unknown,
    signal?: AbortSignal,
): Promise<JsonResult<T>> {
    const response = await fetch(url, {
        method: 'POST',
        signal,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-XSRF-TOKEN': xsrfToken(),
            'X-Requested-With': 'XMLHttpRequest',
        },
        body: JSON.stringify(body),
    });

    if (response.ok) {
        return { ok: true, data: (await response.json()) as T };
    }

    let message = 'Something went wrong.';

    try {
        const data = await response.json();
        const first = data.errors ? Object.values(data.errors)[0] : null;
        message = (Array.isArray(first) ? first[0] : data.message) ?? message;
    } catch {
        // The body was not JSON. Keep the generic message.
    }

    return { ok: false, status: response.status, message: String(message) };
}
