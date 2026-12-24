import { expect, it, vi } from 'vitest'
import { formConfig } from '../react/helpers'
import { loadStylesheets, printed, put, rootOf, visible } from './helpers'

const entries = {
    button: () => import('../../../ui/elements/button'),
    screens: () => import('../../../ui/elements/screens'),
}

it.each(['button', 'screens'] as const)('does nothing when a page has its file twice: %s', async (name) => {
    const define = vi.spyOn(customElements, 'define')
    await entries[name]()
    const defined = define.mock.calls.length
    expect(defined).toBeGreaterThan(0)

    vi.resetModules()
    await entries[name]()

    expect(define).toHaveBeenCalledTimes(defined)
    define.mockRestore()
})

it('goes on with the first file', () => {
    const element = put('feedback-board-button', printed(formConfig()))
    loadStylesheets()

    expect(visible(element)).toBe(true)
    expect(rootOf(element).querySelectorAll('.fb-launcher')).toHaveLength(1)
})
