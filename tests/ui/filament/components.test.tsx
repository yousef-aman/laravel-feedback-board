import { cleanup, render } from '@testing-library/react'
import { version } from 'react'
import { renderToString } from 'react-dom/server'
import { afterEach, describe, expect, it } from 'vitest'
import { components } from '../../../ui/filament/components'

const script = '/vendor/feedback-board/screens.js?id=1a2b3c'
const board = components['feedback-board-kanban']

function printed(container: ParentNode, element: string): unknown {
    return JSON.parse(container.querySelector(`${element} > script[type="application/json"]`)?.textContent ?? 'null')
}

afterEach(() => {
    cleanup()
    document.head.innerHTML = ''
})

// The panel's package asks for React 19, which loads a script once however often it is rendered.
describe.skipIf(Number.parseInt(version) < 19)('the components for a Filament panel', () => {
    it('gives each element its configuration, and loads its script once', () => {
        const { container } = render(
            <>
                {board({ script, config: { v: 1 } })}
                {components['feedback-board-reports']({ script, config: { v: 2 } })}
            </>,
        )

        expect(printed(container, 'feedback-board-kanban.fb-scope')).toEqual({ v: 1 })
        expect(printed(container, 'feedback-board-reports.fb-scope')).toEqual({ v: 2 })
        expect([...document.querySelectorAll(`script[src="${script}"]`)].map((found) => found.getAttribute('type'))).toEqual(['module'])
    })

    it('prints the new configuration into the same element', () => {
        const { container, rerender } = render(board({ script, config: { api: { query: 'user=1' } } }))
        const element = container.querySelector('feedback-board-kanban')

        rerender(board({ script, config: { api: { query: 'user=2' } } }))

        expect(container.querySelector('feedback-board-kanban')).toBe(element)
        expect(printed(container, 'feedback-board-kanban')).toEqual({ api: { query: 'user=2' } })
    })

    it('leaves the heading to the page of the panel', () => {
        const { container } = render(components['feedback-board-reports']({ script, config: { v: 1 } }))

        expect(container.querySelector('feedback-board-reports')?.hasAttribute('no-heading')).toBe(true)
    })

    it('survives any text when the server renders the page', () => {
        const config = { app: { name: '</script><script>alert(1)</script>&amp;' } }

        document.body.innerHTML = renderToString(board({ script, config }))

        expect(document.body.querySelectorAll('script:not([src])')).toHaveLength(1)
        expect(printed(document.body, 'feedback-board-kanban')).toEqual(config)
        document.body.innerHTML = ''
    })

    it('shows nothing to a user who may not open the screen', () => {
        expect(render(board({ script, config: null })).container.innerHTML).toBe('')
        expect(document.head.innerHTML).toBe('')
    })
})
