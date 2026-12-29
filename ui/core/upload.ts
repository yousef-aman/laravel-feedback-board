import { followServer } from './clock'
import { type Answer, type Headers, ReportApiError, request } from './request'

const STALL = 60_000

export type Progress = (percent: number) => void

/** `key` is for an image that stands in the text of what it belongs to. */
export function fileForm(file: File, key?: string, fields: Readonly<Record<string, string | boolean>> = {}): FormData {
    const form = new FormData()
    for (const [name, value] of Object.entries(fields)) form.append(name, typeof value === 'boolean' ? String(Number(value)) : value)
    form.append('file', file, file.name)
    if (key !== undefined) form.append('key', key)

    return form
}

function send(url: string, headers: Headers, form: FormData, onProgress: Progress): Promise<Answer> {
    return new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest()
        const header = (name: string) => xhr.getResponseHeader(name)
        let timer: ReturnType<typeof setTimeout> | undefined
        const wait = () => {
            clearTimeout(timer)
            timer = setTimeout(() => xhr.abort(), STALL)
        }
        const fail = () => {
            clearTimeout(timer)
            reject(new ReportApiError('Network error', 0))
        }

        xhr.open('POST', url)
        for (const [name, value] of Object.entries(headers)) xhr.setRequestHeader(name, value)
        xhr.upload.onprogress = (event) => {
            wait()
            if (event.lengthComputable && event.total > 0) onProgress(Math.min(100, Math.round((event.loaded / event.total) * 100)))
        }
        xhr.onreadystatechange = () => {
            if (xhr.readyState === 2) followServer(header)
        }
        xhr.onerror = fail
        xhr.onabort = fail
        xhr.onload = () => {
            clearTimeout(timer)
            resolve({ status: xhr.status, text: xhr.responseText, header, redirected: xhr.responseURL !== new URL(url, document.baseURI).href })
        }

        wait()
        xhr.send(form)
    })
}

/** Apart from request(), so a bundle that sends no files can leave it out. */
export function upload<T>(url: string, form: FormData, onProgress: Progress = () => undefined, headers: Headers = {}): Promise<T> {
    return request(url, { body: form, headers, send: (all) => send(url, all, form, onProgress) })
}
