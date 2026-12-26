import { describe, expect, it } from 'vitest'
import { t } from '../../../ui/core/text'

const strings = {
    kanban: { heading: 'Board', unread: ':count new' },
    form: { too_large: ':name is larger than :size MB.' },
    greetings: { all: ':name, :Name, :NAME' },
}

describe('t', () => {
    it('finds a text by its dotted key', () => {
        expect(t(strings, 'kanban.heading')).toBe('Board')
        expect(t(strings, 'kanban.unread', { count: 3 })).toBe('3 new')
    })

    it('gives the key back for a missing text, a group and a name every object has', () => {
        for (const key of ['kanban.missing', 'missing.group', 'kanban', 'kanban.heading.more', 'kanban.toString', 'constructor', '']) {
            expect(t(strings, key)).toBe(key)
        }
    })

    it('follows the case of the placeholder', () => {
        expect(t(strings, 'greetings.all', { name: 'sara' })).toBe('sara, Sara, SARA')
        expect(t(strings, 'greetings.all', { name: 'émile' })).toBe('émile, Émile, ÉMILE')
        expect(t(strings, 'greetings.all', { name: 'سارة' })).toBe('سارة, سارة, سارة')
    })

    it('fills the longer name first', () => {
        expect(t({ line: ':count of :counted' }, 'line', { count: 1, counted: 9 })).toBe('1 of 9')
    })

    it('needs no space after a placeholder', () => {
        expect(t({ line: ':countأيام' }, 'line', { count: 4 })).toBe('4أيام')
    })

    it('never replaces inside a value', () => {
        expect(t(strings, 'form.too_large', { name: ':size.png', size: 10 })).toBe(':size.png is larger than 10 MB.')
        expect(t(strings, 'form.too_large', { name: '$& $1.png', size: 10 })).toBe('$& $1.png is larger than 10 MB.')
    })

    it('leaves a placeholder without a value as it is', () => {
        expect(t(strings, 'form.too_large', { size: 10 })).toBe(':name is larger than 10 MB.')
        expect(t(strings, 'kanban.unread')).toBe(':count new')
    })
})
