import type { CreatedReport, ReportInput } from './types'

export class ReportApiError extends Error {
    readonly status: number
    readonly errors: Readonly<Record<string, readonly string[]>>

    constructor(message: string, status: number, errors: Readonly<Record<string, readonly string[]>> = {}) {
        super(message)
        this.name = 'ReportApiError'
        this.status = status
        this.errors = errors
    }
}

function csrfHeaders(): Record<string, string> {
    const cookie = document.cookie.split('; ').find((part) => part.startsWith('XSRF-TOKEN='))
    if (cookie !== undefined) {
        return { 'X-XSRF-TOKEN': decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)) }
    }
    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
    return token ? { 'X-CSRF-TOKEN': token } : {}
}

function baseHeaders(): Record<string, string> {
    return { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...csrfHeaders() }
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
    const message = isRecord(body) && typeof body['message'] === 'string' ? body['message'] : `Request failed with status ${status}`
    const errors: Record<string, readonly string[]> = {}
    if (isRecord(body) && isRecord(body['errors'])) {
        for (const [field, messages] of Object.entries(body['errors'])) {
            if (Array.isArray(messages)) errors[field] = messages.filter((item): item is string => typeof item === 'string')
        }
    }
    return new ReportApiError(message, status, errors)
}

function dataOf(status: number, body: unknown): Record<string, unknown> {
    if (isRecord(body) && isRecord(body['data'])) return body['data']
    throw failureFrom(status, body)
}

export async function createReport(url: string, input: ReportInput): Promise<CreatedReport> {
    let response: Response
    try {
        response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { ...baseHeaders(), 'Content-Type': 'application/json' },
            body: JSON.stringify(input),
        })
    } catch {
        throw new ReportApiError('Network error', 0)
    }

    const body = parse(await response.text().catch(() => ''))
    if (!response.ok) throw failureFrom(response.status, body)

    return dataOf(response.status, body) as unknown as CreatedReport
}

export function uploadFile(url: string, file: File, onProgress: (percent: number) => void): Promise<void> {
    return new Promise((resolve, reject) => {
        const request = new XMLHttpRequest()
        request.open('POST', url)
        for (const [name, value] of Object.entries(baseHeaders())) request.setRequestHeader(name, value)

        request.upload.onprogress = (event) => {
            if (event.lengthComputable && event.total > 0) onProgress(Math.min(100, Math.round((event.loaded / event.total) * 100)))
        }
        request.onerror = () => reject(new ReportApiError('Network error', 0))
        request.onload = () => {
            const body = parse(request.responseText)
            if (request.status < 200 || request.status >= 300) return reject(failureFrom(request.status, body))
            try {
                dataOf(request.status, body)
                resolve()
            } catch (error) {
                reject(error)
            }
        }

        const form = new FormData()
        form.append('file', file, file.name)
        request.send(form)
    })
}
