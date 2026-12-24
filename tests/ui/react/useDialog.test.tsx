import { act, cleanup, createEvent, fireEvent, render, within } from '@testing-library/react'
import { StrictMode, useRef, useState } from 'react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { Dialog, Drawer } from '../../../ui/react/parts/Drawer'
import { InScreen, shadowPlace } from './helpers'

afterEach(() => {
    cleanup()
    document.body.innerHTML = ''
    expect(document.documentElement.style.overflow).toBe('')
})

/** Presses a key and says whether the browser would still act on it. */
function press(target: Element, key: string, init: { shiftKey?: boolean; isComposing?: boolean; keyCode?: number } = {}): boolean {
    const event = createEvent.keyDown(target, { key, ...init })
    fireEvent(target, event)

    return !event.defaultPrevented
}

function button(place: HTMLElement, name: string): HTMLElement {
    return within(place).getByRole('button', { name })
}

function Contents({ name }: { name: string }) {
    return (
        <>
            <button type="button">{name} first</button>
            <textarea aria-label={`${name} text`} />
            <button type="button">{name} last</button>
        </>
    )
}

describe.each(['page', 'shadow root'])('one dialog in a %s', (where) => {
    function open(contents = <Contents name="Drawer" />) {
        const { place, root } = where === 'page' ? { place: document.body.appendChild(document.createElement('div')), root: document } : shadowPlace()
        const close = vi.fn()
        render(
            <Drawer open onClose={close} labelledBy="x">
                {contents}
            </Drawer>,
            { container: place },
        )

        return { place, close, active: () => root.activeElement }
    }

    it('takes the focus and keeps it', () => {
        const { place, active } = open()
        const first = button(place, 'Drawer first')
        const last = button(place, 'Drawer last')
        expect(active()).toBe(first)

        expect(press(first, 'Tab', { shiftKey: true })).toBe(false)
        expect(active()).toBe(last)
        expect(press(last, 'Tab')).toBe(false)
        expect(active()).toBe(first)
        expect(press(first, 'Tab')).toBe(true)
    })

    it('takes the last steps itself, because Safari passes over the buttons and leaves', () => {
        const { place, active } = open()
        const [first, field, last] = [button(place, 'Drawer first'), within(place).getByRole('textbox'), button(place, 'Drawer last')]
        act(() => field.focus())

        expect(press(field, 'Tab')).toBe(false)
        expect(active()).toBe(last)

        act(() => field.focus())
        expect(press(field, 'Tab', { shiftKey: true })).toBe(false)
        expect(active()).toBe(first)
    })

    it('goes on from the place that was pressed when nothing there takes the focus', () => {
        const { place, active } = open(
            <>
                <Contents name="Before" />
                <p>Words</p>
                <Contents name="After" />
            </>,
        )
        const pressWords = () => {
            act(() => (active() as HTMLElement).blur())
            fireEvent.pointerDown(within(place).getByText('Words'), { composed: true })
        }

        pressWords()
        expect(press(document.body, 'Tab')).toBe(false)
        expect(active()).toBe(button(place, 'After first'))

        pressWords()
        expect(press(document.body, 'Tab', { shiftKey: true })).toBe(false)
        expect(active()).toBe(button(place, 'Before last'))
    })

    it('stops at the chosen one of several radios', () => {
        const { place, active } = open(
            <>
                <button type="button">First</button>
                {['a', 'b', 'c'].map((value) => (
                    <input key={value} type="radio" name="level" aria-label={value} defaultChecked={value === 'b'} />
                ))}
            </>,
        )
        const chosen = within(place).getByRole('radio', { name: 'b' })

        expect(press(button(place, 'First'), 'Tab')).toBe(false)
        expect(active()).toBe(chosen)
        expect(press(chosen, 'Tab')).toBe(false)
        expect(active()).toBe(button(place, 'First'))
    })

    it('fetches the focus when it is outside', () => {
        const { place, active } = open()
        const outside = document.createElement('button')
        document.body.append(outside)
        act(() => outside.focus())

        expect(press(outside, 'Tab')).toBe(false)
        expect(active()).toBe(button(place, 'Drawer first'))
    })

    it('closes once with Escape, wherever the focus is', () => {
        const { place, close } = open()

        // Handled, so Safari does not leave its full screen too.
        expect(press(within(place).getByRole('textbox'), 'Escape')).toBe(false)
        expect(close).toHaveBeenCalledTimes(1)
        expect(press(document.body, 'Escape')).toBe(false)
        expect(close).toHaveBeenCalledTimes(2)
    })

    it('leaves Escape to an input method that is composing a character', () => {
        const { place, close } = open()
        const field = within(place).getByRole('textbox')

        expect(press(field, 'Escape', { isComposing: true })).toBe(true)
        expect(press(field, 'Escape', { keyCode: 229 })).toBe(true)
        expect(close).not.toHaveBeenCalled()
    })

    it('leaves out controls that cannot be seen', () => {
        const { place, active } = open()
        const last = button(place, 'Drawer last')
        last.checkVisibility = () => false

        expect(press(button(place, 'Drawer first'), 'Tab', { shiftKey: true })).toBe(false)
        expect(active()).toBe(within(place).getByRole('textbox'))
    })

    it('holds the focus itself when there is nothing in it to focus', () => {
        const { place, active } = open(<p>Loading</p>)
        const panel = within(place).getByRole('dialog')
        expect(active()).toBe(panel)
        expect(press(panel, 'Tab')).toBe(false)
        expect(active()).toBe(panel)
    })
})

it('closes with the function of the last render', () => {
    const [first, second] = [vi.fn(), vi.fn()]
    const drawer = (close: () => void) => (
        <Drawer open onClose={close} labelledBy="x">
            <Contents name="Drawer" />
        </Drawer>
    )
    const { rerender } = render(drawer(first))
    rerender(drawer(second))
    press(document.body, 'Escape')
    expect(first).not.toHaveBeenCalled()
    expect(second).toHaveBeenCalledTimes(1)
})

it('leaves the page as it was, without an empty style', () => {
    const { documentElement: page } = document
    page.removeAttribute('style')
    const { unmount } = render(
        <Drawer open onClose={vi.fn()} labelledBy="x">
            <Contents name="Drawer" />
        </Drawer>,
    )
    expect(page.style.overflow).toBe('hidden')
    unmount()
    expect(page.hasAttribute('style')).toBe(false)
})

it.each([
    [15, '15px'],
    [0, '4px'],
])('fills the place of a scrollbar %i pixels wide while the page cannot scroll', (scrollbar, padding) => {
    const { documentElement: page } = document
    const width = vi.spyOn(page, 'clientWidth', 'get').mockReturnValue(window.innerWidth - scrollbar)
    page.style.paddingRight = '4px'
    const drawer = (open: boolean) => (
        <Drawer open={open} onClose={vi.fn()} labelledBy="x">
            <Contents name="Drawer" />
        </Drawer>
    )
    const { rerender } = render(drawer(true))
    expect(page.style.paddingRight).toBe(padding)
    rerender(drawer(false))
    expect(page.style.paddingRight).toBe('4px')
    page.style.paddingRight = ''
    width.mockRestore()
})

it('closes with Escape although the element keeps the keys of its fields', () => {
    const { host, place } = shadowPlace()
    for (const type of ['keydown', 'keypress', 'keyup']) host.addEventListener(type, (event) => event.stopPropagation())
    const page = vi.fn()
    document.addEventListener('keydown', page)
    const close = vi.fn()
    render(
        <Drawer open onClose={close} labelledBy="x">
            <Contents name="Drawer" />
        </Drawer>,
        { container: place },
    )

    press(within(place).getByRole('textbox'), 'Escape')
    document.removeEventListener('keydown', page)
    expect(page).not.toHaveBeenCalled()
    expect(close).toHaveBeenCalledTimes(1)
})

describe('several dialogs', () => {
    let show: (names: readonly string[]) => void

    /** A drawer on the page, a dialog in a shadow root, and one more on the page. */
    function Three({ place }: { place: HTMLElement }) {
        const [open, setOpen] = useState<readonly string[]>([])
        const openers = { drawer: useRef<HTMLButtonElement>(null), dialog: useRef<HTMLButtonElement>(null) }
        const close = (name: string) => () => setOpen((names) => names.filter((other) => other !== name))
        show = setOpen

        return (
            <>
                <h1>Heading</h1>
                <button ref={openers.drawer} type="button">
                    Open the drawer
                </button>
                <Drawer open={open.includes('drawer')} onClose={close('drawer')} labelledBy="x" opener={openers.drawer}>
                    <Contents name="Drawer" />
                    <button ref={openers.dialog} type="button">
                        Open the dialog
                    </button>
                </Drawer>
                <InScreen overlay={place}>
                    <Dialog open={open.includes('dialog')} onClose={close('dialog')} labelledBy="x" opener={openers.dialog}>
                        <Contents name="Dialog" />
                    </Dialog>
                </InScreen>
                <Drawer open={open.includes('last')} onClose={close('last')} labelledBy="x">
                    <Contents name="Last" />
                </Drawer>
            </>
        )
    }

    function draw() {
        const { place, root } = shadowPlace()
        render(<Three place={place} />, { container: document.body.appendChild(document.createElement('div')) })

        return { place, root }
    }

    const scrolls = () => document.documentElement.style.overflow !== 'hidden'

    it('lets only the topmost one handle a key', () => {
        const { place, root } = draw()
        act(() => show(['drawer']))
        act(() => show(['drawer', 'dialog']))
        const last = button(place, 'Dialog last')
        act(() => last.focus())
        expect(press(last, 'Tab')).toBe(false)
        expect(root.activeElement).toBe(button(place, 'Dialog first'))

        press(within(place).getByRole('textbox'), 'Escape')
        expect(within(place).queryByRole('dialog')).toBeNull()
        expect(button(document.body, 'Drawer first')).toBeDefined()

        press(document.body, 'Escape')
        expect(within(document.body).queryByRole('dialog')).toBeNull()
    })

    it('gives the focus back one by one', () => {
        draw()
        act(() => show(['drawer']))
        act(() => show(['drawer', 'dialog']))
        act(() => show(['drawer']))
        expect(document.activeElement).toBe(button(document.body, 'Open the dialog'))
        act(() => show([]))
        expect(document.activeElement).toBe(button(document.body, 'Open the drawer'))
    })

    it('keeps the focus in the top one when the lower one closes, then gives it to what opened that', () => {
        const { place, root } = draw()
        act(() => show(['drawer']))
        act(() => show(['drawer', 'dialog']))
        act(() => show(['dialog']))
        expect(root.activeElement).toBe(button(place, 'Dialog first'))
        expect(scrolls()).toBe(false)

        act(() => show([]))
        expect(document.activeElement).toBe(button(document.body, 'Open the drawer'))
        expect(scrolls()).toBe(true)
    })

    it('goes to the dialog below when what opened the one on top is gone', () => {
        const { place } = draw()
        act(() => show(['drawer']))
        const opener = button(document.body, 'Open the dialog') as HTMLButtonElement
        act(() => show(['drawer', 'dialog']))
        opener.disabled = true
        press(within(place).getByRole('textbox'), 'Escape')
        expect(document.activeElement).toBe(button(document.body, 'Drawer first'))
    })

    it('opens above another one what was pressed outside of it', () => {
        draw()
        act(() => show(['last']))
        act(() => show(['last', 'drawer']))
        expect(document.activeElement).toBe(button(document.body, 'Drawer first'))

        press(document.body, 'Escape')
        expect(document.activeElement).toBe(button(document.body, 'Last first'))
    })

    describe('one that nobody pressed anything for', () => {
        const late = () => within(document.body).queryByRole('button', { name: 'Last first' })
        const backdrop = () => Array.from(document.querySelectorAll('.fb-slide-over__backdrop')).pop() as Element

        it('waits out of sight, and shows when that is closed', () => {
            draw()
            act(() => show(['drawer']))
            const field = within(document.body).getByRole('textbox', { name: 'Drawer text' })
            act(() => field.focus())
            act(() => show(['drawer', 'last']))
            expect(document.activeElement).toBe(field)
            expect(late()).toBeNull()
            expect(getComputedStyle(backdrop()).visibility).toBe('hidden')

            press(field, 'Escape')
            expect(button(document.body, 'Last first')).toBe(document.activeElement)
            expect(getComputedStyle(backdrop()).visibility).toBe('visible')
            expect(scrolls()).toBe(false)

            press(document.body, 'Escape')
            expect(within(document.body).queryByRole('dialog', { hidden: true })).toBeNull()
            expect(scrolls()).toBe(true)
        })

        it('waits for all that are open', () => {
            const { place } = draw()
            act(() => show(['drawer']))
            act(() => show(['drawer', 'dialog']))
            act(() => show(['drawer', 'dialog', 'last']))

            press(within(place).getByRole('textbox'), 'Escape')
            expect(document.activeElement).toBe(button(document.body, 'Open the dialog'))
            expect(late()).toBeNull()

            press(document.body, 'Escape')
            expect(late()).toBe(document.activeElement)
        })

        it('can be closed while it waits', () => {
            draw()
            act(() => show(['drawer']))
            act(() => show(['drawer', 'last']))
            act(() => show(['drawer']))
            expect(document.activeElement).toBe(button(document.body, 'Drawer first'))

            press(document.body, 'Escape')
            expect(document.activeElement).toBe(button(document.body, 'Open the drawer'))
            expect(scrolls()).toBe(true)
        })
    })

    it.each([
        ['drawer', 'dialog', 'last'],
        ['last', 'drawer', 'dialog'],
        ['dialog', 'last', 'drawer'],
    ])('lets the page scroll again after the last one: %s, %s, %s', (...order) => {
        document.documentElement.style.overflow = 'scroll'
        draw()
        act(() => show(['drawer']))
        act(() => show(['drawer', 'dialog']))
        act(() => show(['drawer', 'dialog', 'last']))

        let left = ['drawer', 'dialog', 'last']
        for (const name of order) {
            expect(scrolls()).toBe(false)
            left = left.filter((other) => other !== name)
            act(() => show(left))
        }
        expect(document.documentElement.style.overflow).toBe('scroll')
        document.documentElement.style.overflow = ''
    })
})

it('knows the dialogs of another build on the same page', async () => {
    vi.resetModules()
    const { Dialog: Other } = await import('../../../ui/react/parts/Drawer')
    expect(Other).not.toBe(Dialog)

    function Both({ open, onClose }: { open: readonly string[]; onClose: (name: string) => void }) {
        const opener = useRef<HTMLButtonElement>(null)

        return (
            <>
                <Drawer open={open.includes('drawer')} onClose={() => onClose('drawer')} labelledBy="x">
                    <button ref={opener} type="button">
                        Open
                    </button>
                </Drawer>
                <Other open={open.includes('other')} onClose={() => onClose('other')} labelledBy="x" opener={opener}>
                    <Contents name="Other" />
                </Other>
            </>
        )
    }

    const closed = vi.fn<(name: string) => void>()
    const { rerender } = render(<Both open={['drawer']} onClose={closed} />)
    rerender(<Both open={['drawer', 'other']} onClose={closed} />)
    press(document.body, 'Escape')
    expect(closed.mock.calls).toEqual([['other']])

    rerender(<Both open={['other']} onClose={closed} />)
    expect(document.documentElement.style.overflow).toBe('hidden')
    rerender(<Both open={[]} onClose={closed} />)
    expect(document.documentElement.style.overflow).toBe('')
})

describe('the focus after closing', () => {
    let setOpen: (open: boolean) => void

    function Page({ opener, headings = true }: { opener?: 'gone' | 'disabled' | 'there'; headings?: boolean }) {
        const [open, set] = useState(false)
        const ref = useRef<HTMLButtonElement>(null)
        setOpen = set

        return (
            <>
                {headings && <h1>Page</h1>}
                <InScreen>
                    {headings && <h1>Screen</h1>}
                    {(opener !== 'gone' || !open) && (
                        <button ref={ref} type="button" disabled={opener === 'disabled'}>
                            Opener
                        </button>
                    )}
                    <Drawer open={open} onClose={() => set(false)} labelledBy="x" {...(opener === undefined ? {} : { opener: ref })}>
                        <Contents name="Drawer" />
                    </Drawer>
                </InScreen>
            </>
        )
    }

    function openAndClose(): void {
        act(() => setOpen(true))
        expect(document.activeElement?.textContent).toBe('Drawer first')
        act(() => setOpen(false))
    }

    it('returns to what opened it, in Strict Mode too', () => {
        render(
            <StrictMode>
                <Page opener="there" />
            </StrictMode>,
        )
        openAndClose()
        expect(document.activeElement?.textContent).toBe('Opener')
    })

    it.each([undefined, 'gone', 'disabled'] as const)("goes to the screen's own heading when the opener is %s", (opener) => {
        render(<Page {...(opener === undefined ? {} : { opener })} />)
        openAndClose()
        expect(document.activeElement?.textContent).toBe('Screen')
        expect(document.activeElement?.getAttribute('tabindex')).toBe('-1')
    })

    it("goes to the page's heading when the screen has none", () => {
        document.body.append(Object.assign(document.createElement('h1'), { textContent: 'Outside' }))
        render(<Page headings={false} />)
        openAndClose()
        expect(document.activeElement?.textContent).toBe('Outside')
    })

    it('does not scroll the page to that heading', () => {
        const focus = vi.spyOn(HTMLElement.prototype, 'focus')
        render(<Page />)
        openAndClose()
        expect(focus.mock.lastCall).toEqual([{ preventScroll: true }])
        focus.mockRestore()
    })

    it('stays where someone already put it', () => {
        const field = document.body.appendChild(document.createElement('input'))
        render(<Page />)
        act(() => setOpen(true))
        act(() => {
            setOpen(false)
            field.focus()
        })
        expect(document.activeElement).toBe(field)
    })

    it('stays inside when the contents took it first', () => {
        render(
            <Drawer open onClose={vi.fn()} labelledBy="x">
                <button type="button">Close</button>
                <input autoFocus aria-label="Name" />
            </Drawer>,
        )
        expect(document.activeElement?.getAttribute('aria-label')).toBe('Name')
    })
})
