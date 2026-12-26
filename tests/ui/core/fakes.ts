import { vi } from 'vitest'
import { ReportApiError } from '../../../ui/core/client'

export interface Sent {
    url: string
    method: string
    headers: Record<string, string>
    body: unknown
}

type Answer = { status: number; body: unknown; headers?: Record<string, string> }

export function answer(status: number, body: unknown, headers: Record<string, string> = {}): Answer {
    return { status, body, headers }
}

/** Answers `fetch` with the given answers in order, the last one again and again. */
export function fakeFetch(...answers: (Answer | 'lost')[]): Sent[] {
    const sent: Sent[] = []
    vi.stubGlobal('fetch', (url: string, init: RequestInit) => {
        const next = answers[Math.min(sent.length, answers.length - 1)]
        sent.push({
            url,
            method: init.method ?? 'GET',
            headers: init.headers as Record<string, string>,
            body: typeof init.body === 'string' ? JSON.parse(init.body) : null,
        })
        if (next === undefined || next === 'lost') return Promise.reject(new TypeError('Failed to fetch'))

        return Promise.resolve(new Response(JSON.stringify(next.body), { status: next.status, headers: next.headers ?? {} }))
    })

    return sent
}

export class FakeUpload implements Sent {
    static all: FakeUpload[] = []

    static install(): void {
        FakeUpload.all = []
        vi.stubGlobal('XMLHttpRequest', FakeUpload)
    }

    static get last(): FakeUpload {
        const upload = FakeUpload.all[FakeUpload.all.length - 1]
        if (upload === undefined) throw new Error('Nothing was uploaded.')

        return upload
    }

    url = ''
    method = ''
    headers: Record<string, string> = {}
    body = new FormData()
    status = 0
    responseText = ''
    responseURL = ''
    readyState = 0
    aborted = false
    upload: { onprogress: ((event: { lengthComputable: boolean; loaded: number; total: number }) => void) | null } = { onprogress: null }
    onload: (() => void) | null = null
    onerror: (() => void) | null = null
    onabort: (() => void) | null = null
    onreadystatechange: (() => void) | null = null
    private answered: Record<string, string> = {}

    constructor() {
        FakeUpload.all.push(this)
    }

    open(method: string, url: string): void {
        this.method = method
        this.url = url
        this.responseURL = new URL(url, document.baseURI).href
    }

    setRequestHeader(name: string, value: string): void {
        this.headers[name] = value
    }

    getResponseHeader(name: string): string | null {
        return this.answered[name] ?? null
    }

    send(body: FormData): void {
        this.body = body
    }

    abort(): void {
        this.aborted = true
        this.onabort?.()
    }

    progress(loaded: number, total: number): void {
        this.upload.onprogress?.({ lengthComputable: true, loaded, total })
    }

    respond(status: number, body: unknown, headers: Record<string, string> = {}): void {
        this.status = status
        this.answered = headers
        this.readyState = 2
        this.onreadystatechange?.()
        this.responseText = typeof body === 'string' ? body : JSON.stringify(body)
        this.readyState = 4
        this.onreadystatechange?.()
        this.onload?.()
    }
}

/** The browser shows the page: a new one, or one that it kept as it was left. */
export function showPage(persisted: boolean): void {
    window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted }))
}

export function file(name: string, type = 'image/png'): File {
    return new File(['0123456789'], name, { type })
}

export async function failure(promise: Promise<unknown>): Promise<ReportApiError> {
    try {
        await promise
    } catch (error) {
        if (error instanceof ReportApiError) return error
        throw error
    }
    throw new Error('expected a rejection')
}
