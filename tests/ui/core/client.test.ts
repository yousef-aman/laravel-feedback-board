// @vitest-environment-options {"url": "http://localhost/"}
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createReport, ReportApiError, uploadFile } from '../../../ui/core/client'
import type { ReportInput } from '../../../ui/core/types'

const URL_WITH_SIGNATURE = 'http://localhost/feedback-board/api/v1/reports?guard=web&locale=en&signature=abc'
const input: ReportInput = { type: 'bug', title: 'T', description: 'D', page: { url: 'http://localhost/orders' } }
const created = { id: 42, url: 'http://localhost/r/42', attachments: { url: 'http://localhost/up?s=1', max_files: 10, open_until: '2026-12-20T05:00:00+00:00' } }

function reply(status: number, body: unknown, raw = false): Response {
    return new Response(raw ? (body as string) : JSON.stringify(body), { status })
}

async function failure(promise: Promise<unknown>): Promise<ReportApiError> {
    try {
        await promise
    } catch (error) {
        if (error instanceof ReportApiError) return error
        throw error
    }
    throw new Error('expected a rejection')
}

beforeEach(() => {
    document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT'
    document.head.innerHTML = ''
})

afterEach(() => {
    vi.unstubAllGlobals()
})

describe('createReport', () => {
    it('posts the report as JSON with the CSRF cookie', async () => {
        document.cookie = 'XSRF-TOKEN=a%3Db%2Fc'
        const fetchMock = vi.fn().mockResolvedValue(reply(201, { data: created }))
        vi.stubGlobal('fetch', fetchMock)

        await createReport(URL_WITH_SIGNATURE, input)

        const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit]
        expect(url).toBe(URL_WITH_SIGNATURE)
        expect(init.method).toBe('POST')
        expect(init.credentials).toBe('same-origin')
        expect(init.headers).toEqual({
            'Accept': 'application/json',
            'Content-Type': 'application/json',
            'Idempotency-Key': expect.stringMatching(/^[0-9a-f]{32}$/) as string,
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': 'a=b/c',
        })
        expect(JSON.parse(init.body as string)).toEqual(input)
    })

    it('falls back to the csrf-token meta tag', async () => {
        document.head.innerHTML = '<meta name="csrf-token" content="tok">'
        const fetchMock = vi.fn().mockResolvedValue(reply(201, { data: created }))
        vi.stubGlobal('fetch', fetchMock)

        await createReport(URL_WITH_SIGNATURE, input)

        const headers = (fetchMock.mock.calls[0] as [string, RequestInit])[1].headers as Record<string, string>
        expect(headers['X-CSRF-TOKEN']).toBe('tok')
        expect(headers['X-XSRF-TOKEN']).toBeUndefined()
    })

    it('returns the created report', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(reply(201, { data: created })))

        await expect(createReport(URL_WITH_SIGNATURE, input)).resolves.toEqual(created)
    })

    it('turns a 422 into field errors', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(reply(422, { message: 'Invalid', errors: { title: ['Too short'] } })))

        const error = await failure(createReport(URL_WITH_SIGNATURE, input))

        expect(error.status).toBe(422)
        expect(error.errors['title']?.[0]).toBe('Too short')
    })

    it('turns a 419, a 429 and a 500 into their status', async () => {
        for (const status of [419, 429, 500]) {
            vi.stubGlobal('fetch', vi.fn().mockResolvedValue(reply(status, { message: 'No' })))

            const error = await failure(createReport(URL_WITH_SIGNATURE, input))

            expect(error.status).toBe(status)
            expect(error.errors).toEqual({})
        }
    })

    it('survives an answer that is not JSON', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(reply(413, '<html>Too large</html>', true)))

        const error = await failure(createReport(URL_WITH_SIGNATURE, input))

        expect(error.status).toBe(413)
        expect(error.errors).toEqual({})
    })

    it('rejects a success that is not the expected document', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(reply(201, '<html></html>', true)))

        expect((await failure(createReport(URL_WITH_SIGNATURE, input))).status).toBe(201)
    })

    it('turns a network failure into status 0', async () => {
        vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('Failed to fetch')))

        expect((await failure(createReport(URL_WITH_SIGNATURE, input))).status).toBe(0)
    })
})

class FakeXhr {
    static last: FakeXhr
    upload: { onprogress: ((event: { lengthComputable: boolean; loaded: number; total: number }) => void) | null } = { onprogress: null }
    onload: (() => void) | null = null
    onerror: (() => void) | null = null
    status = 0
    responseText = ''
    responseURL = ''
    method = ''
    url = ''
    headers: Record<string, string> = {}
    body: unknown = null
    withCredentials = false

    constructor() {
        FakeXhr.last = this
    }

    open(method: string, url: string): void {
        this.method = method
        this.url = this.responseURL = url
    }

    setRequestHeader(name: string, value: string): void {
        this.headers[name] = value
    }

    send(body: unknown): void {
        this.body = body
    }

    finish(status: number, text: string): void {
        this.status = status
        this.responseText = text
        this.onload?.()
    }
}

describe('uploadFile', () => {
    beforeEach(() => {
        vi.stubGlobal('XMLHttpRequest', FakeXhr)
    })

    it('uploads one file as multipart with its own name and reports progress', async () => {
        document.cookie = 'XSRF-TOKEN=tok'
        const seen: number[] = []
        const file = new File(['0123456789'], 'shot.png', { type: 'image/png' })

        const promise = uploadFile('http://localhost/up?s=1', file, (percent) => seen.push(percent))
        const xhr = FakeXhr.last
        xhr.upload.onprogress?.({ lengthComputable: true, loaded: 4, total: 10 })
        xhr.finish(201, JSON.stringify({ data: { id: 1, name: 'shot.png', size: 10 } }))
        await promise

        expect(xhr.method).toBe('POST')
        expect(xhr.url).toBe('http://localhost/up?s=1')
        expect(xhr.withCredentials).toBe(false)
        expect(xhr.headers).toEqual({ 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': 'tok' })
        const sent = (xhr.body as FormData).get('file') as File
        expect(sent.name).toBe('shot.png')
        expect(seen).toEqual([40])
    })

    it('rejects an upload the server refuses', async () => {
        const promise = uploadFile('http://localhost/up', new File(['x'], 'a.png'), () => undefined)
        FakeXhr.last.finish(409, JSON.stringify({ message: 'Closed' }))

        expect((await failure(promise)).status).toBe(409)
    })

    it('turns a network failure into status 0', async () => {
        const promise = uploadFile('http://localhost/up', new File(['x'], 'a.png'), () => undefined)
        FakeXhr.last.onerror?.()

        expect((await failure(promise)).status).toBe(0)
    })

    it('rejects a success that is not the expected document', async () => {
        const promise = uploadFile('http://localhost/up', new File(['x'], 'a.png'), () => undefined)
        FakeXhr.last.finish(200, '<html>Sign in</html>')

        expect((await failure(promise)).status).toBe(200)
    })

    it('survives an answer that is not JSON', async () => {
        const promise = uploadFile('http://localhost/up', new File(['x'], 'a.png'), () => undefined)
        FakeXhr.last.finish(413, '<html></html>')

        expect((await failure(promise)).status).toBe(413)
    })
})
