import { createReport, ReportApiError, uploadFile } from './client'
import type { PostedComment } from './contract'
import { attachToComment } from './screens'
import type { Api } from './screens'
import type { CreatedReport, FormConfig, ReportInput } from './types'
import type { OutgoingFile } from './written'

export type SendState =
    | { step: 'sending' }
    | { step: 'uploading'; current: number; total: number; percent: number }
    | { step: 'sent'; report: CreatedReport; failed: readonly string[] }
    | { step: 'failed'; status: number; errors: Readonly<Record<string, readonly string[]>> }

/** One by one. A file that fails does not stop the others; gives those that did. */
async function sendEach(files: readonly OutgoingFile[], send: (file: OutgoingFile, index: number) => Promise<unknown>): Promise<readonly OutgoingFile[]> {
    const failed: OutgoingFile[] = []
    for (const [index, file] of files.entries()) await send(file, index).catch(() => failed.push(file))

    return failed
}

export async function sendReport(config: FormConfig, input: ReportInput, files: readonly OutgoingFile[], onState: (state: SendState) => void): Promise<void> {
    onState({ step: 'sending' })

    let report: CreatedReport
    try {
        report = await createReport(config.urls.reports, input)
    } catch (error) {
        onState(error instanceof ReportApiError ? { step: 'failed', status: error.status, errors: error.errors } : { step: 'failed', status: 0, errors: {} })
        return
    }

    const failed = await sendEach(files, ({ file, key }, index) => {
        const progress = (percent: number) => onState({ step: 'uploading', current: index + 1, total: files.length, percent })
        progress(0)

        return uploadFile(report.attachments.url, file, progress, key)
    })

    onState({ step: 'sent', report, failed: failed.map(({ file }) => file.name) })
}

/** Attaches files to what is saved already; the percent counts them all. */
export function attachAll(
    files: readonly OutgoingFile[],
    attach: (file: OutgoingFile, onProgress: (percent: number) => void) => Promise<unknown>,
    onProgress: (percent: number) => void,
): Promise<readonly OutgoingFile[]> {
    return sendEach(files, (file, index) => {
        const progress = (percent: number) => onProgress(Math.round((index * 100 + percent) / files.length))
        progress(0)

        return attach(file, progress)
    })
}

/** Posts a comment with its first image, then attaches the others one by one; the percent counts them all. */
export async function sendComment<Report>(
    api: Api,
    files: readonly OutgoingFile[],
    post: (file: OutgoingFile | null, onProgress: (percent: number) => void) => Promise<PostedComment<Report>>,
    onProgress: (percent: number) => void,
): Promise<{ posted: PostedComment<Report>; failed: readonly OutgoingFile[] }> {
    const [first = null, ...others] = files
    if (first !== null) onProgress(0)
    const posted = await post(first, (percent) => onProgress(Math.round(percent / files.length)))
    const failed = await attachAll(
        others,
        ({ file, key }, progress) => attachToComment(api, posted.comment_id, file, progress, key),
        (percent) => onProgress(Math.round((100 + percent * others.length) / files.length)),
    )

    return { posted, failed }
}
