import { once } from './once'
import { request } from './request'
import type { CreatedReport, ReportInput } from './types'
import { type Progress, upload } from './upload'

export { ReportApiError } from './request'

export function createReport(url: string, input: ReportInput): Promise<CreatedReport> {
    return once([url, input.type, input.title, input.description], null, (headers) => request(url, { body: input, headers }))
}

export async function uploadFile(url: string, file: File, onProgress: Progress): Promise<void> {
    const form = new FormData()
    form.append('file', file, file.name)
    await upload(url, form, onProgress)
}
