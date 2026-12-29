import { fireEvent, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import '../../../ui/elements/screens'
import { boardConfig, Server, settle, visit } from '../react/board/helpers'
import { dialogHosts, links, loadStylesheets, printed, put, rootOf, settled } from './helpers'

const { style } = document.documentElement

let server: Server

beforeEach(() => {
    visit('/developers')
    server = new Server()
})

afterEach(async () => {
    document.body.replaceChildren()
    await settled()
    vi.unstubAllGlobals()
})

async function arrive(): Promise<void> {
    loadStylesheets()
    await settle()
}

function board(): HTMLElement {
    return put('feedback-board-kanban', printed(boardConfig()))
}

function card(element: HTMLElement, id: number): HTMLElement {
    return rootOf(element).querySelector(`[data-report="${id}"]`) as HTMLElement
}

function dialogs(): HTMLElement[] {
    return dialogHosts().flatMap((host) => Array.from(rootOf(host).querySelectorAll<HTMLElement>('.fb-root > .fb-scope [role="dialog"]')))
}

async function open(element: HTMLElement, id: number): Promise<HTMLElement> {
    fireEvent.click(card(element, id))
    await settle()

    return dialogs()[0] as HTMLElement
}

it('draws the cards of its API in its shadow root, and asks for them once', async () => {
    const element = board()
    expect(server.asked).toEqual([])
    await arrive()

    expect(rootOf(element).querySelectorAll('.fb-root > .fb-scope .fb-card')).toHaveLength(10)
    expect(server.asked).toEqual(['GET board'])
})

it('opens a card in the place of the dialogs, and closes it with Escape from a field', async () => {
    const element = board()
    await arrive()
    const dialog = await open(element, 5)
    const heard = vi.fn()
    document.addEventListener('keydown', heard)

    expect(within(dialog).getByRole('heading', { level: 2 }).textContent).toBe('Checkout adds the delivery fee twice')
    expect(window.location.search).toBe('?report=5')
    expect(style.overflow).toBe('hidden')

    within(dialog).getByRole('textbox', { name: 'Comment' }).focus()
    await userEvent.keyboard('{Escape}')
    document.removeEventListener('keydown', heard)

    expect(dialogs()).toEqual([])
    expect(heard).not.toHaveBeenCalled()
    expect(window.location.search).toBe('')
    expect(style.overflow).toBe('')
    expect(document.activeElement).toBe(element)
    expect(rootOf(element).activeElement).toBe(card(element, 5))
})

it('opens the card that the address names when the place of the dialogs is ready too', async () => {
    visit('/developers?report=5')
    const element = board()
    links(rootOf(element))[0]?.dispatchEvent(new Event('load'))
    await settle()
    expect(server.asked).toEqual([])

    await arrive()
    expect(dialogs()).toHaveLength(1)
    expect(dialogs()[0]?.contains(rootOf(dialogHosts()[0] ?? null).activeElement)).toBe(true)
})

it('takes an open card with it when it is taken out, and asks for nothing more', async () => {
    const element = board()
    await arrive()
    await open(element, 5)
    server.asked.length = 0

    element.remove()
    await settled()
    window.dispatchEvent(new Event('focus'))
    document.dispatchEvent(new Event('visibilitychange'))
    await settle()

    expect(dialogHosts()).toEqual([])
    expect(style.overflow).toBe('')
    expect(server.asked).toEqual([])
})

it('scrolls after its card is closed in a page that was left with it, kept as HTML and brought back', async () => {
    const element = board()
    await arrive()
    await open(element, 5)
    const page = document.body.innerHTML
    const locked = style.cssText
    document.body.replaceChildren()
    await settled()

    style.cssText = locked
    document.body.innerHTML = page
    await arrive()
    expect(dialogs()).toHaveLength(1)

    await userEvent.keyboard('{Escape}')
    expect(dialogs()).toEqual([])
    expect(style.overflow).toBe('')
})

it('leaves another board on the page alone', async () => {
    const [one, two] = [board(), board()]
    await arrive()

    await open(two, 5)
    expect(dialogs()).toHaveLength(1)
    await userEvent.keyboard('{Escape}')
    expect(rootOf(two).activeElement).toBe(card(two, 5))
    expect(rootOf(one).activeElement).toBeNull()

    one.remove()
    await settled()
    await open(two, 7)
    expect(dialogs()).toHaveLength(1)
})
