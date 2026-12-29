import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createReport, ReportApiError, uploadFile } from '../../../ui/core/client'
import type { PostedComment } from '../../../ui/core/contract'
import { sendComment, sendReport } from '../../../ui/core/send'
import type { SendState } from '../../../ui/core/send'
import type { CreatedReport, FormConfig, ReportInput } from '../../../ui/core/types'
import { FakeUpload } from './fakes'
import type { OutgoingFile } from '../../../ui/core/written'

vi.mock('../../../ui/core/client', async (importOriginal) => ({
    ...(await importOriginal<typeof import('../../../ui/core/client')>()),
    createReport: vi.fn(),
    uploadFile: vi.fn(),
}))

const config = { urls: { reports: 'http://localhost/reports?sig=1' } } as FormConfig
const input: ReportInput = { type: 'bug', title: 'T', description: 'D', page: { url: 'http://localhost/' } }
const report: CreatedReport = { id: 7, url: 'http://localhost/r/7', attachments: { url: 'http://localhost/up?sig=2', max_files: 10, open_until: '2026-12-20T05:00:00+00:00' } }

const create = vi.mocked(createReport)
const upload = vi.mocked(uploadFile)
const png = (name: string) => new File(['x'], name, { type: 'image/png' })

function run(files: File[]): { states: SendState[]; done: Promise<void> } {
    const states: SendState[] = []
    return { states, done: sendReport(config, input, files.map((file) => ({ file })), (state) => states.push(state)) }
}

beforeEach(() => {
    vi.resetAllMocks()
    create.mockResolvedValue(report)
    upload.mockResolvedValue(undefined)
})

describe('sendReport', () => {
    it('goes through sending and sent with no files', async () => {
        const { states, done } = run([])
        await done

        expect(states).toEqual([{ step: 'sending' }, { step: 'sent', report, failed: [] }])
        expect(create).toHaveBeenCalledWith(config.urls.reports, input)
    })

    it('uploads files one at a time, in order', async () => {
        const settle: Array<() => void> = []
        upload.mockImplementation(() => new Promise<void>((resolve) => settle.push(resolve)))
        const { states, done } = run([png('a.png'), png('b.png')])

        await vi.waitFor(() => expect(upload).toHaveBeenCalledTimes(1))
        expect(states[states.length - 1]).toEqual({ step: 'uploading', current: 1, total: 2, percent: 0 })
        settle[0]?.()
        await vi.waitFor(() => expect(upload).toHaveBeenCalledTimes(2))
        expect(states[states.length - 1]).toEqual({ step: 'uploading', current: 2, total: 2, percent: 0 })
        settle[1]?.()
        await done

        expect(upload.mock.calls.map((call) => call[1].name)).toEqual(['a.png', 'b.png'])
        expect(states[states.length - 1]).toEqual({ step: 'sent', report, failed: [] })
    })

    it('reports the percent of the file being sent', async () => {
        upload.mockImplementation((_url, _file, onProgress) => {
            onProgress(55)
            return Promise.resolve()
        })
        const { states, done } = run([png('a.png')])
        await done

        expect(states).toContainEqual({ step: 'uploading', current: 1, total: 1, percent: 55 })
    })

    it('names the files that failed and still sends the rest', async () => {
        upload.mockImplementation((_url, file) => (file.name === 'b.png' ? Promise.reject(new ReportApiError('no', 422, {})) : Promise.resolve()))
        const { states, done } = run([png('a.png'), png('b.png'), png('c.png')])
        await done

        expect(upload).toHaveBeenCalledTimes(3)
        expect(states[states.length - 1]).toEqual({ step: 'sent', report, failed: ['b.png'] })
    })

    it('uploads to the URL the create answer gave', async () => {
        const { done } = run([png('a.png')])
        await done

        expect(upload.mock.calls[0]?.[0]).toBe('http://localhost/up?sig=2')
    })

    it('reports a failed create with its status and errors, and uploads nothing', async () => {
        create.mockRejectedValue(new ReportApiError('Invalid', 422, { title: ['Required'] }))
        const { states, done } = run([png('a.png')])
        await done

        expect(states).toEqual([{ step: 'sending' }, { step: 'failed', status: 422, errors: { title: ['Required'] } }])
        expect(upload).not.toHaveBeenCalled()
    })

    it('never rejects', async () => {
        create.mockRejectedValue(new Error('boom'))
        const { states, done } = run([])

        await expect(done).resolves.toBeUndefined()
        expect(states[states.length - 1]).toEqual({ step: 'failed', status: 0, errors: {} })
    })
})

describe('sendComment', () => {
    const api = { url: 'http://localhost/api/v1', query: 'signature=1' }
    const posted: PostedComment<{ id: number }> = { comment_id: 9, report: { id: 5 } }

    beforeEach(() => FakeUpload.install())
    afterEach(() => vi.unstubAllGlobals())

    it('posts the comment with its first image, then the others one by one', async () => {
        const post = vi.fn((_file: OutgoingFile | null, onProgress: (percent: number) => void) => {
            onProgress(50)
            return Promise.resolve(posted)
        })
        const percents: number[] = []
        const done = sendComment(api, [{ file: png('a.png') }, { file: png('b.png') }, { file: png('c.png') }, { file: png('d.png'), key: 'keyforimage' }], post, (percent) => percents.push(percent))

        await vi.waitFor(() => expect(FakeUpload.all).toHaveLength(1))
        expect(post.mock.calls[0]?.[0]?.file.name).toBe('a.png')
        expect(FakeUpload.last.url).toBe('http://localhost/api/v1/comments/9/attachments?signature=1')
        FakeUpload.last.progress(1, 2)
        FakeUpload.last.respond(201, { data: { id: 1 } })
        await vi.waitFor(() => expect(FakeUpload.all).toHaveLength(2))
        FakeUpload.last.respond(422, { message: 'Not an image.', errors: { file: ['Not an image.'] } })
        await vi.waitFor(() => expect(FakeUpload.all).toHaveLength(3))
        FakeUpload.last.respond(201, { data: { id: 2 } })

        await expect(done).resolves.toEqual({ posted, failed: [{ file: expect.objectContaining({ name: 'c.png' }) as File }] })
        expect(post).toHaveBeenCalledTimes(1)
        expect(FakeUpload.all.map((upload) => (upload.body.get('file') as File).name)).toEqual(['b.png', 'c.png', 'd.png'])
        expect(FakeUpload.all.map((upload) => upload.body.get('key'))).toEqual([null, null, 'keyforimage'])
        expect(percents).toEqual([0, 13, 25, 38, 50, 75])
    })

    it('posts a comment without an image', async () => {
        const post = vi.fn(() => Promise.resolve(posted))
        const onProgress = vi.fn()

        await expect(sendComment(api, [], post, onProgress)).resolves.toEqual({ posted, failed: [] })
        expect(post).toHaveBeenCalledWith(null, expect.any(Function))
        expect(onProgress).not.toHaveBeenCalled()
    })

    it('fails as a whole, and attaches nothing, when the comment itself is not saved', async () => {
        const refused = new ReportApiError('Invalid', 422, { body: ['Required'] })

        await expect(sendComment(api, [{ file: png('a.png') }, { file: png('b.png') }], () => Promise.reject(refused), () => undefined)).rejects.toBe(refused)
        expect(FakeUpload.all).toHaveLength(0)
    })
})
