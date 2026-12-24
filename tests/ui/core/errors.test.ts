import { describe, expect, it } from 'vitest'
import { ReportApiError } from '../../../ui/core/client'
import { errorText } from '../../../ui/core/errors'

const strings = {
    form: { error_session: 'Your session has expired.' },
    screens: { load_failed: 'This could not be loaded.', not_saved: 'This was not saved.', too_many: 'Too many requests.' },
}

describe('errorText', () => {
    it.each([401, 419])('says that the session ended for a %i', (status) => {
        expect(errorText(new ReportApiError('No', status), strings, 'write')).toBe('Your session has expired.')
        expect(errorText(new ReportApiError('No', status), strings, 'read')).toBe('Your session has expired.')
    })

    it('asks to wait after too many requests', () => {
        expect(errorText(new ReportApiError('No', 429), strings, 'write')).toBe('Too many requests.')
    })

    it('shows the first message of a 422', () => {
        const error = new ReportApiError('Invalid', 422, { body: [], file: ['Not an image.', 'Too big.'], name: ['Too long.'] })

        expect(errorText(error, strings, 'write')).toBe('Not an image.')
    })

    it('says what did not work for everything else', () => {
        for (const error of [new ReportApiError('Down', 500), new ReportApiError('Network error', 0), new ReportApiError('Invalid', 422), new TypeError('x'), 'x']) {
            expect(errorText(error, strings, 'write')).toBe('This was not saved.')
            expect(errorText(error, strings, 'read')).toBe('This could not be loaded.')
        }
    })
})
