import { createReport, ReportApiError, uploadFile } from './client'
import type { PostedComment } from './contract'
import { attachToComment } from './screens'
import type { Api } from './screens'
import type { CreatedReport, FormConfig, ReportInput } from './types'

export type SendState =
    | { step: 'sending' }
    | { step: 'uploading'; current: number; total: number; percent: number }
    | { step: 'sent'; report: CreatedReport; failed: readonly string[] }
    | { step: 'failed'; status: number; errors: Readonly<Record<string, readonly string[]>> }

export async function sendReport(config: FormConfig, input: ReportInput, files: readonly File[], onState: (state: SendState) => void): Promise<void> {
    onState({ step: 'sending' })

    let report: CreatedReport
    try {
        report = await createReport(config.urls.reports, input)
    } catch (error) {
        onState(error instanceof ReportApiError ? { step: 'failed', status: error.status, errors: error.errors } : { step: 'failed', status: 0, errors: {} })
        return
    }

    const failed: string[] = []
    for (const [index, file] of files.entries()) {
        const progress = (percent: number) => onState({ step: 'uploading', current: index + 1, total: files.length, percent })
        progress(0)
        try {
            await uploadFile(report.attachments.url, file, progress)
        } catch {
            failed.push(file.name)
        }
    }

    onState({ step: 'sent', report, failed })
}

/** Posts a comment with its first image, then attaches the others one by one; the percent counts them all. */
export async function sendComment<Report>(
    api: Api,
    files: readonly File[],
    post: (file: File | null, onProgress: (percent: number) => void) => Promise<PostedComment<Report>>,
    onProgress: (percent: number) => void,
): Promise<{ posted: PostedComment<Report>; failed: readonly string[] }> {
    const progressOf = (index: number) => (percent: number) => onProgress(Math.round((index * 100 + percent) / files.length))
    const [first = null, ...others] = files
    if (first !== null) onProgress(0)
    const posted = await post(first, progressOf(0))

    const failed: string[] = []
    for (const [index, file] of others.entries()) {
        const progress = progressOf(index + 1)
        progress(0)
        try {
            await attachToComment(api, posted.comment_id, file, progress)
        } catch {
            failed.push(file.name)
        }
    }

    return { posted, failed }
}
