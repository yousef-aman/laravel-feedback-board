import { cleanup, fireEvent, render } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { Dialog, Drawer } from '../../../../ui/react/parts/Drawer'

afterEach(cleanup)

describe.each([
    ['Drawer', Drawer, {}, 'fb-slide-over', 'fb-slide-over__panel'],
    ['wide Drawer', Drawer, { wide: true }, 'fb-slide-over fb-slide-over--wide', 'fb-slide-over__panel'],
    ['Dialog', Dialog, {}, 'fb-dialog', 'fb-dialog__panel'],
    ['Dialog with a panel class', Dialog, { panelClass: 'fb-agents__panel' }, 'fb-dialog', 'fb-dialog__panel fb-agents__panel'],
] as const)('%s', (_name, Part, props, layer, panel) => {
    it('draws a labelled dialog over a backdrop that closes it', () => {
        const close = vi.fn()
        const { container } = render(
            <Part open onClose={close} labelledBy="heading" id="layer" {...props}>
                <h2 id="heading">Report</h2>
            </Part>,
        )
        const name = layer.split(' ')[0]
        expect(container.innerHTML).toBe(
            `<div class="${layer}" id="layer"><div class="${name}__backdrop"></div>` +
                `<div class="${panel}" role="dialog" aria-modal="true" aria-labelledby="heading" tabindex="-1"><h2 id="heading">Report</h2></div></div>`,
        )

        fireEvent.click(container.querySelector('h2') as Element)
        expect(close).not.toHaveBeenCalled()
        fireEvent.click(container.querySelector(`.${name}__backdrop`) as Element)
        expect(close).toHaveBeenCalledTimes(1)
    })

    it('draws nothing while it is closed', () => {
        const { container } = render(
            <Part open={false} onClose={vi.fn()} labelledBy="heading" {...props}>
                <h2 id="heading">Report</h2>
            </Part>,
        )
        expect(container.innerHTML).toBe('')
    })
})
