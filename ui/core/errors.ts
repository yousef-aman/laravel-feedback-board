import type { StringTree } from './contract'
import { ReportApiError } from './request'
import { t } from './text'

/** Nobody is signed in, or somebody else than the page is for. */
export function isSignedOut(error: unknown): boolean {
    return error instanceof ReportApiError && error.status === 401
}

/** What to tell the person when a request failed. */
export function errorText(error: unknown, strings: StringTree, during: 'read' | 'write'): string {
    if (error instanceof ReportApiError) {
        if (error.status === 401 || error.status === 419) return t(strings, 'form.error_session')
        if (error.status === 429) return t(strings, 'screens.too_many')
        const message = error.status === 422 ? Object.values(error.errors).flat()[0] : undefined
        if (message !== undefined) return message
    }

    return t(strings, during === 'write' ? 'screens.not_saved' : 'screens.load_failed')
}
