import { followServer } from './clock'
import type { RefusalCode } from './contract'

const ANSWER_TIMEOUT = 30_000

export class ReportApiError extends Error {
    readonly status: number
    readonly errors: Readonly<Record<string, readonly string[]>>
    /** Why a 409 refused, and the resource as it stands now when the answer has it. */
    readonly code: RefusalCode | null
    readonly data: unknown

    constructor(message: string, status: number, errors: Readonly<Record<string, readonly string[]>> = {}, code: RefusalCode | null = null, data: unknown = null) {
        super(message)
        this.name = 'ReportApiError'
        this.status = status
        this.errors = errors
        this.code = code
        this.data = data
    }
}

export type Headers = Readonly<Record<string, string>>

export interface Answer {
    status: number
    text: string
    header: (name: string) => string | null
    /** Whether it came from another address than the one that was asked. */
    redirected: boolean
}

export interface Call {
    /** Posted as JSON; without one the call reads. */
    body?: object
    headers?: Headers
    /** Whether `{data: null}` is an answer. */
    nullable?: boolean
    /** Sends the body in another way than as JSON. */
    send?: (headers: Headers) => Promise<Answer>
}

/** The tokens to try, in order. */
function csrfTokens(): Headers[] {
    const tokens: Headers[] = []
    const cookie = document.cookie.split('; ').find((part) => part.startsWith('XSRF-TOKEN='))
    if (cookie !== undefined) {
        try {
            tokens.push({ 'X-XSRF-TOKEN': decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)) })
        } catch {
            // Not a token Laravel wrote.
        }
    }
    const page = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
    if (page) tokens.push({ 'X-CSRF-TOKEN': page })

    return tokens
}

async function exchange(url: string, headers: Headers, body: object | undefined): Promise<Answer> {
    const abort = new AbortController()
    let timer: ReturnType<typeof setTimeout> | undefined
    const wait = () => {
        clearTimeout(timer)
        timer = setTimeout(() => abort.abort(), ANSWER_TIMEOUT)
    }
    wait()
    // In the back/forward cache the time runs on, but the answer waits until the page is back.
    window.addEventListener('pageshow', wait)
    const common = { credentials: 'same-origin', signal: abort.signal } as const
    try {
        const response = await fetch(
            url,
            body === undefined
                ? { ...common, cache: 'no-store', headers }
                : { ...common, method: 'POST', headers: { ...headers, 'Content-Type': 'application/json' }, body: JSON.stringify(body) },
        )
        const header = (name: string) => response.headers.get(name)
        followServer(header)

        return { status: response.status, text: await response.text().catch(() => ''), header, redirected: response.redirected }
    } catch {
        throw new ReportApiError('Network error', 0)
    } finally {
        clearTimeout(timer)
        window.removeEventListener('pageshow', wait)
    }
}

function statusOf({ status, header }: Answer): number {
    return status === 403 && header('X-CSRF-Error') !== null ? 419 : status
}

function parse(text: string): unknown {
    try {
        return JSON.parse(text)
    } catch {
        return null
    }
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null
}

function failureFrom(status: number, body: unknown): ReportApiError {
    const answer = isRecord(body) ? body : {}
    const message = typeof answer['message'] === 'string' ? answer['message'] : `Request failed with status ${status}`
    const errors: Record<string, readonly string[]> = {}
    if (isRecord(answer['errors'])) {
        for (const [field, messages] of Object.entries(answer['errors'])) {
            if (Array.isArray(messages)) errors[field] = messages.filter((item): item is string => typeof item === 'string')
        }
    }
    if (status !== 409) return new ReportApiError(message, status, errors)

    return new ReportApiError(message, status, errors, typeof answer['code'] === 'string' ? (answer['code'] as RefusalCode) : null, answer['data'] ?? null)
}

export async function request<T>(url: string, { body, headers = {}, nullable = false, send = (all) => exchange(url, all, body) }: Call = {}): Promise<T> {
    const attempt = (token: Headers) => send({ 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...headers, ...token })
    const ours = new URL(url, document.baseURI).origin === window.location.origin
    const [token = {}, otherToken] = body !== undefined && ours ? csrfTokens() : []
    let answer = await attempt(token)
    // Another Laravel app on this domain may have written the cookie. A refused token means that nothing was done.
    if (statusOf(answer) === 419 && otherToken !== undefined) answer = await attempt(otherToken)

    const status = statusOf(answer)
    const parsed = parse(answer.text)
    const data = isRecord(parsed) ? parsed['data'] : undefined
    if (status >= 200 && status < 300 && (isRecord(data) || (nullable && data === null))) return data as T

    // Some apps send who is not signed in to their login page, also when JSON was asked for.
    throw failureFrom(answer.redirected && parsed === null ? 401 : status, parsed)
}
