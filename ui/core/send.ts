import { createReport, ReportApiError, uploadFile } from './client'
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
