import { once } from './once'
import { request } from './request'
import type { CreatedReport, ReportInput } from './types'
import { fileForm, type Progress, upload } from './upload'

export { ReportApiError } from './request'

export function createReport(url: string, input: ReportInput): Promise<CreatedReport> {
    return once([url, input.type, input.title, input.description, input.format], null, (headers) => request(url, { body: input, headers }))
}

export async function uploadFile(url: string, file: File, onProgress: Progress, key?: string): Promise<void> {
    await upload(url, fileForm(file, key), onProgress)
}
