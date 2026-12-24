import { cleanup, fireEvent, render, within } from '@testing-library/react'
import { useRef } from 'react'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { Dialog, Drawer } from '../../../ui/react/parts/Drawer'
import { usePaste } from '../../../ui/react/usePaste'
import { InScreen, shadowPlace } from './helpers'

const pasted = vi.fn<(name: string, target: EventTarget | null) => void>()

beforeEach(() => void pasted.mockReset())

afterEach(() => {
    cleanup()
    document.body.innerHTML = ''
})

function Area({ name }: { name: string }) {
    const area = useRef<HTMLDivElement>(null)
    usePaste(area, (_, target) => pasted(name, target))

    return (
        <div ref={area}>
            <input aria-label={name} />
        </div>
    )
}

/** An area in no dialog, one in a drawer, and one in a dialog above that, in a shadow root. */
function draw({ dialog = true, drawer = true } = {}) {
    const { host, place } = shadowPlace()
    function Page() {
        const opener = useRef<HTMLButtonElement>(null)

        return (
            <>
                <Area name="Page" />
                <button ref={opener} type="button">
                    Open
                </button>
                <Drawer open={drawer} onClose={vi.fn()} labelledBy="x" opener={opener}>
                    <Area name="Drawer" />
                </Drawer>
                <InScreen overlay={place}>
                    <Dialog open={dialog} onClose={vi.fn()} labelledBy="x" opener={opener}>
                        <Area name="Dialog" />
                    </Dialog>
                </InScreen>
            </>
        )
    }
    render(<Page />, { container: document.body.appendChild(document.createElement('div')) })

    return { host, field: (name: string) => within(name === 'Dialog' ? place : document.body).getByRole('textbox', { name }) }
}

const names = () => pasted.mock.calls.map(([name]) => name)

it.each(['Page', 'Drawer', 'Dialog'])('gets what is pasted in it once, with the real target: %s', (name) => {
    const { field } = draw()
    fireEvent.paste(field(name), { composed: true })
    expect(pasted.mock.calls).toEqual([[name, field(name)]])
})

it('gets what is pasted with nothing focused, in the topmost dialog only', () => {
    const { host } = draw()
    fireEvent.paste(document.body)
    expect(names()).toEqual(['Dialog'])

    // Safari names the host of the shadow root when a button in there has the focus.
    fireEvent.paste(host)
    expect(names()).toEqual(['Dialog', 'Dialog'])
})

it('leaves alone what the page behind gets, and what somebody has taken', () => {
    const { field } = draw({ dialog: false })
    const other = document.body.appendChild(document.createElement('input'))
    fireEvent.paste(other)

    const take = (event: Event) => event.preventDefault()
    field('Drawer').addEventListener('paste', take)
    fireEvent.paste(field('Drawer'))
    expect(names()).toEqual([])
})

it('gets nothing from the body outside a dialog', () => {
    draw({ dialog: false, drawer: false })
    fireEvent.paste(document.body)
    expect(names()).toEqual([])
})
