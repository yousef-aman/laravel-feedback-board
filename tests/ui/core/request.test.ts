// @vitest-environment-options {"url": "http://localhost/orders/5"}
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createReport, uploadFile } from '../../../ui/core/client'
import { loadButtonConfig } from '../../../ui/core/screens'
import type { ReportInput } from '../../../ui/core/types'
import { answer, failure, fakeFetch, FakeUpload, file, showPage } from './fakes'

const REPORTS = 'http://localhost/feedback-board/api/v1/reports?signature=abc'
const input: ReportInput = { type: 'bug', title: 'T', description: 'D', page: { url: 'http://localhost/orders/5' } }
const created = { id: 42, url: 'http://localhost/r/42', attachments: { url: 'http://localhost/up', max_files: 10, open_until: '2026-12-24T05:00:00+00:00' } }
const noProgress = () => undefined

function hangingFetch(): void {
    vi.stubGlobal('fetch', (_url: string, init: RequestInit) => new Promise((_resolve, reject) => {
        init.signal?.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError')))
    }))
}

function pageToken(token: string): void {
    document.head.innerHTML = `<meta name="csrf-token" content="${token}">`
}

beforeEach(() => {
    document.cookie = 'XSRF-TOKEN=cookie'
    document.head.innerHTML = ''
    FakeUpload.install()
})

afterEach(() => {
    vi.useRealTimers()
    vi.unstubAllGlobals()
})

describe('timeouts', () => {
    it('gives up on an answer after 30 seconds', async () => {
        vi.useFakeTimers()
        hangingFetch()
        const failed = failure(createReport(REPORTS, input))
        let settled = false
        void failed.then(() => (settled = true))

        await vi.advanceTimersByTimeAsync(29_000)
        expect(settled).toBe(false)
        await vi.advanceTimersByTimeAsync(1000)

        expect((await failed).status).toBe(0)
    })

    it('gives the answer its 30 seconds again when the browser brings the page back', async () => {
        vi.useFakeTimers()
        hangingFetch()
        const failed = failure(createReport(REPORTS, input))
        let settled = false
        void failed.then(() => (settled = true))

        await vi.advanceTimersByTimeAsync(29_999)
        showPage(true)
        await vi.advanceTimersByTimeAsync(29_999)
        expect(settled).toBe(false)
        await vi.advanceTimersByTimeAsync(1)

        expect((await failed).status).toBe(0)
    })

    it('cuts an upload only after 60 seconds without progress', async () => {
        vi.useFakeTimers()
        const failed = failure(uploadFile('http://localhost/up', file('a.png'), noProgress))
        const upload = FakeUpload.last

        for (const loaded of [1, 2, 3]) {
            await vi.advanceTimersByTimeAsync(59_000)
            upload.progress(loaded, 10)
        }
        expect(upload.aborted).toBe(false)
        await vi.advanceTimersByTimeAsync(60_000)

        expect(upload.aborted).toBe(true)
        expect((await failed).status).toBe(0)
    })

    it('cuts an upload that never gets under way', async () => {
        vi.useFakeTimers()
        const failed = failure(uploadFile('http://localhost/up', file('a.png'), noProgress))
        await vi.advanceTimersByTimeAsync(60_000)

        expect(FakeUpload.last.aborted).toBe(true)
        expect((await failed).status).toBe(0)
    })

    it('leaves no timer behind', async () => {
        vi.useFakeTimers()
        fakeFetch(answer(201, { data: created }))
        await createReport(REPORTS, input)
        const uploading = uploadFile('http://localhost/up', file('a.png'), noProgress)
        FakeUpload.last.respond(201, { data: { id: 1 } })
        await uploading
        const lost = failure(uploadFile('http://localhost/up', file('b.png'), noProgress))
        FakeUpload.last.onerror?.()
        await lost

        expect(vi.getTimerCount()).toBe(0)
        showPage(true)
        expect(vi.getTimerCount()).toBe(0)
    })
})

describe('the CSRF token', () => {
    it('stays on the page\'s own origin', async () => {
        pageToken('page')
        for (const url of ['http://other.test/reports', 'https://localhost/reports', 'http://localhost:8080/reports', '//other.test/reports']) {
            const sent = fakeFetch(answer(201, { data: created }))
            await createReport(url, input)

            expect(sent[0]?.headers).not.toHaveProperty('X-XSRF-TOKEN')
            expect(sent[0]?.headers).not.toHaveProperty('X-CSRF-TOKEN')
        }

        void uploadFile('http://other.test/up', file('a.png'), noProgress).catch(noProgress)
        expect(FakeUpload.last.headers).toEqual({ 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' })
    })

    it('goes along to an address without a host', async () => {
        const sent = fakeFetch(answer(201, { data: created }))
        await createReport('/feedback-board/api/v1/reports', input)

        expect(sent[0]?.headers['X-XSRF-TOKEN']).toBe('cookie')
    })

    it('comes from the page when the cookie cannot be read', async () => {
        document.cookie = 'XSRF-TOKEN=%E0%A4%A'
        pageToken('page')
        const sent = fakeFetch(answer(201, { data: created }))
        await createReport(REPORTS, input)

        expect(sent[0]?.headers['X-CSRF-TOKEN']).toBe('page')
    })

    it('is tried once more from the page when the cookie\'s was refused', async () => {
        pageToken('page')
        const sent = fakeFetch(answer(419, { message: 'CSRF token mismatch.' }), answer(201, { data: created }))

        await expect(createReport(REPORTS, input)).resolves.toEqual(created)

        expect(sent.map(({ headers }) => [headers['X-XSRF-TOKEN'], headers['X-CSRF-TOKEN']])).toEqual([['cookie', undefined], [undefined, 'page']])
        expect(sent[1]?.body).toEqual(sent[0]?.body)
        expect(sent[1]?.headers['Idempotency-Key']).toBe(sent[0]?.headers['Idempotency-Key'])
    })

    it('is tried once more for an upload too', async () => {
        pageToken('page')
        const uploading = uploadFile('http://localhost/up', file('a.png'), noProgress)
        FakeUpload.last.respond(419, { message: 'CSRF token mismatch.' })
        await vi.waitFor(() => expect(FakeUpload.all).toHaveLength(2))
        FakeUpload.last.respond(201, { data: { id: 1 } })
        await uploading

        expect(FakeUpload.last.headers['X-CSRF-TOKEN']).toBe('page')
        expect(FakeUpload.last.headers).not.toHaveProperty('X-XSRF-TOKEN')
        expect((FakeUpload.last.body.get('file') as File).name).toBe('a.png')
    })

    it('is tried only once more, and not at all when there is nothing else to try', async () => {
        pageToken('page')
        const twice = fakeFetch(answer(419, { message: 'No' }))
        expect((await failure(createReport(REPORTS, input))).status).toBe(419)
        expect(twice).toHaveLength(2)

        document.head.innerHTML = ''
        const once = fakeFetch(answer(419, { message: 'No' }))
        expect((await failure(createReport(REPORTS, input))).status).toBe(419)
        expect(once).toHaveLength(1)

        pageToken('page')
        document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT'
        const fromPage = fakeFetch(answer(419, { message: 'No' }))
        expect((await failure(createReport(REPORTS, input))).status).toBe(419)
        expect(fromPage).toHaveLength(1)
    })
})

describe('answers', () => {
    it('reads a 403 about the token as an ended session', async () => {
        fakeFetch(answer(403, { message: 'Forbidden' }, { 'X-CSRF-Error': 'missing' }))
        expect((await failure(createReport(REPORTS, input))).status).toBe(419)

        fakeFetch(answer(403, { message: 'Forbidden' }))
        expect((await failure(createReport(REPORTS, input))).status).toBe(403)

        const uploading = failure(uploadFile('http://localhost/up', file('a.png'), noProgress))
        FakeUpload.last.respond(403, { message: 'Forbidden' }, { 'X-CSRF-Error': 'missing' })
        expect((await uploading).status).toBe(419)
    })

    it('reads a redirect to a login page as an ended session, but not one to the same answer elsewhere', async () => {
        const page = '<!DOCTYPE html><title>Sign in</title>'
        const redirected = (body: string) => vi.stubGlobal('fetch', () => Promise.resolve(Object.defineProperty(new Response(body), 'redirected', { value: true })))
        redirected(page)
        expect((await failure(createReport(REPORTS, input))).status).toBe(401)
        redirected(JSON.stringify({ data: created }))
        await expect(createReport(REPORTS, input)).resolves.toEqual(created)
        vi.stubGlobal('fetch', () => Promise.resolve(new Response(page)))
        expect((await failure(createReport(REPORTS, input))).status).toBe(200)

        const answered = (url: string, body: unknown) => {
            const uploading = failure(uploadFile('/up', file('a.png'), noProgress))
            FakeUpload.last.responseURL = url
            FakeUpload.last.respond(200, body)

            return uploading
        }
        expect((await answered('http://localhost/login', page)).status).toBe(401)
        expect((await answered('http://localhost/up', page)).status).toBe(200)
    })

    it('carries the code and the document of a refusal', async () => {
        fakeFetch(answer(409, { message: 'Reopened', code: 'reopened', data: { id: 7 } }))
        const refused = await failure(createReport(REPORTS, input))
        expect([refused.status, refused.message, refused.code, refused.data]).toEqual([409, 'Reopened', 'reopened', { id: 7 }])

        fakeFetch(answer(409, { message: 'Late', code: 'late' }))
        const late = await failure(createReport(REPORTS, input))
        expect([late.code, late.data]).toEqual(['late', null])
    })

    it('has neither a code nor a document for any other failure', async () => {
        fakeFetch(answer(500, { message: 'Down', code: 'busy', data: { id: 7 } }))
        const down = await failure(createReport(REPORTS, input))

        expect([down.code, down.data]).toEqual([null, null])
    })

    it('refuses a success without a document', async () => {
        for (const body of [{ id: 42 }, { data: null }, { data: 'yes' }, null, []]) {
            fakeFetch(answer(200, body))

            expect((await failure(createReport(REPORTS, input))).status).toBe(200)
        }
    })

    it('sets the clock by the server', async () => {
        vi.resetModules()
        const client = await import('../../../ui/core/client')
        const { serverNow } = await import('../../../ui/core/clock')
        const server = Date.parse('2030-01-01T00:00:00Z')

        fakeFetch(answer(201, { data: created }, { Date: new Date(server).toUTCString() }))
        await client.createReport(REPORTS, input)
        expect(Math.abs(serverNow() - server)).toBeLessThan(2000)

        const uploading = client.uploadFile('http://localhost/up', file('a.png'), noProgress)
        FakeUpload.last.respond(201, { data: { id: 1 } }, { Date: new Date(server + 3_600_000).toUTCString() })
        await uploading
        expect(Math.abs(serverNow() - server - 3_600_000)).toBeLessThan(2000)
    })
})

describe('the idempotency key', () => {
    const keys = (sent: readonly { headers: Record<string, string> }[]) => sent.map(({ headers }) => headers['Idempotency-Key'])

    it('is the same when a failed attempt is repeated unchanged, and another one after an edit', async () => {
        const sent = fakeFetch('lost', answer(500, { message: 'Down' }), 'lost', 'lost', answer(201, { data: created }))
        const edited = { ...input, title: 'Another title' }

        for (const next of [input, { ...input }, edited, input, input]) await createReport(REPORTS, next).catch(noProgress)

        const [first, second, third, fourth, fifth] = keys(sent)
        expect(second).toBe(first)
        expect(third).not.toBe(first)
        expect(fourth).toBe(first)
        expect(fifth).toBe(first)
    })

    it('does not depend on the page the form is open on', async () => {
        const sent = fakeFetch('lost', answer(201, { data: created }))
        await createReport(REPORTS, { ...input, title: 'Moved' }).catch(noProgress)
        await createReport(REPORTS, { ...input, title: 'Moved', page: { url: 'http://localhost/elsewhere' } })

        expect(keys(sent)[1]).toBe(keys(sent)[0])
    })

    it('is new once a report was saved', async () => {
        const sent = fakeFetch(answer(201, { data: created }))
        await createReport(REPORTS, input)
        await createReport(REPORTS, input)

        expect(keys(sent)[1]).not.toBe(keys(sent)[0])
    })

    it('works where crypto.randomUUID is missing', async () => {
        vi.stubGlobal('crypto', { getRandomValues: crypto.getRandomValues.bind(crypto) })
        const sent = fakeFetch(answer(201, { data: created }))
        await createReport(REPORTS, input)

        expect(keys(sent)[0]).toMatch(/^[0-9a-f]{32}$/)
    })
})

describe('loadButtonConfig', () => {
    it('reads the configuration, or null for someone without access', async () => {
        const sent = fakeFetch(answer(200, { data: { v: 1, access: 'form' } }), answer(200, { data: null }))
        const url = 'http://localhost/feedback-board/api/v1/config?lang=ar'

        await expect(loadButtonConfig(url)).resolves.toEqual({ v: 1, access: 'form' })
        await expect(loadButtonConfig(url)).resolves.toBeNull()
        expect(sent[0]).toEqual({ url, method: 'GET', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, body: null })
    })
})
