// @vitest-environment-options {"url": "https://app.test/feedback-board/kanban"}
import { act, cleanup, fireEvent, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { MockInstance } from 'vitest'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { Answer } from './helpers'
import { alerts, boardConfig, button, draw, ok, recorded, Server, settle, visit } from './helpers'

const CREATE = 'POST agent-keys'
const REVOKE = 'POST agent-keys/1/revoke'
const LOST = 'This was not saved. Try again.'
const issued = recorded.agentKeysIssued.data

let server: Server
let confirm: MockInstance<(text?: string) => boolean>

beforeEach(() => {
    visit('/feedback-board/kanban')
    localStorage.clear()
    server = new Server().on(CREATE, { status: 201, body: recorded.agentKeysIssued }).on(REVOKE, ok(recorded.agentKeysRevoked))
    confirm = vi.fn(() => true)
    vi.stubGlobal('confirm', confirm)
})

afterEach(() => {
    cleanup()
    vi.unstubAllGlobals()
    vi.useRealTimers()
    Reflect.deleteProperty(navigator, 'clipboard')
})

const dialog = () => screen.getByRole('dialog', { name: 'Connect your coding agent' })
const name = () => screen.getByLabelText<HTMLInputElement>('Key name')
const levels = () => screen.queryAllByRole<HTMLInputElement>('radio')
const chosen = () => levels().find((radio) => radio.checked)?.value
const waysToClose: [string, () => Promise<unknown>][] = [
    ['its button', () => userEvent.click(button('Close', dialog()))],
    ['Escape', () => userEvent.keyboard('{Escape}')],
    ['a click beside it', () => userEvent.click(document.querySelector('.fb-dialog__backdrop') as Element)],
]
const blocks = () => Array.from(dialog().querySelectorAll('pre'))
const keys = () => Array.from(dialog().querySelectorAll('.fb-agents__key')).map((key) => Array.from(key.querySelectorAll('.fb-agents__about > *'), (part) => part.textContent))
/** What was asked after the board. */
const since = () => server.asked.slice(1)

async function connect(config = boardConfig(), strict = false): Promise<void> {
    await draw(config, { strict })
    await userEvent.click(button('Connect your agent'))
    await settle()
}

async function create(called: string): Promise<void> {
    await userEvent.type(name(), called)
    await userEvent.click(button('Create key'))
    await settle()
}

async function revoke(called: string): Promise<void> {
    const row = within(dialog()).getByText(called).closest('li') as HTMLElement
    await userEvent.click(button('Revoke', row))
    await settle()
}

describe('the button', () => {
    it('is beside the filters, for who may have keys', async () => {
        await draw()
        const bar = document.querySelector('.fb-kanban__bar')
        expect(Array.from(bar?.children ?? []).map((element) => [element.tagName, element.className])).toEqual([
            ['DIV', 'fb-filters'],
            ['SELECT', 'fb-select fb-kanban__label'],
            ['DIV', ''],
        ])
        expect(button('Connect your agent').className).toBe('fb-btn fb-btn--sm')
        expect(since()).toEqual([])
    })

    it('is not there for anybody else', async () => {
        await draw(boardConfig({ agents: null }))
        expect(screen.queryByRole('button', { name: 'Connect your agent' })).toBeNull()
        expect(document.querySelector('.fb-kanban__bar')?.children).toHaveLength(2)
    })
})

describe('the dialog', () => {
    it('has a form and the keys there are', async () => {
        await connect(boardConfig(), true)

        expect(since()).toEqual(['GET agent-keys'])
        expect(dialog().className).toBe('fb-dialog__panel fb-agents__panel')
        expect(Array.from(dialog().children).map((element) => [element.tagName, element.className])).toEqual([
            ['DIV', 'fb-agents__head'],
            ['DIV', 'fb-agents__body'],
            ['BUTTON', 'fb-icon-btn fb-agents__close'],
        ])
        expect(document.activeElement).toBe(name())
        expect([name().type, name().maxLength, name().getAttribute('aria-required'), name().dir, name().autocomplete]).toEqual(['text', 60, 'true', 'auto', 'off'])
        expect(within(screen.getByRole('group', { name: 'What this key may do' })).getAllByRole('radio')).toHaveLength(3)
        expect(levels().map((radio) => [radio.value, radio.parentElement?.className, radio.parentElement?.textContent])).toEqual([
            ['notes', 'fb-type', 'NotesReads reports, writes internal notes, links a pull request.'],
            ['drafts', 'fb-type', 'DraftsAlso prepares the reply that ends a report; a developer sends it from the board.'],
            ['send', 'fb-type', "SendAlso sends it after you approve it in Claude Code's prompt."],
        ])
        expect(chosen()).toBe('notes')
        expect(keys()).toEqual([
            ['ci', 'Notes', '5 days ago · Never used'],
            ['laptop', 'Send', '2 weeks ago · Used 2 hours ago'],
        ])
        const time = dialog().querySelector('time')
        expect([time?.dateTime, time?.title]).toEqual(['2026-06-10T09:00:00+00:00', '2026-06-10T09:00:00+00:00'])
    })

    it('does not speak of levels when there is only one', async () => {
        await connect(boardConfig({ agents: { levels: ['notes'] } }))
        expect(levels()).toEqual([])
        expect(screen.queryByText('What this key may do')).toBeNull()
        expect(keys()).toEqual([
            ['ci', '5 days ago · Never used'],
            ['laptop', '2 weeks ago · Used 2 hours ago'],
        ])

        await create('phone')
        expect(since()[1]).toBe('POST agent-keys {"name":"phone","level":"notes"}')
    })

    it('says that there are no keys', async () => {
        server.on('GET agent-keys', ok({ data: [] }))
        await connect()
        expect(within(dialog()).getByText('No keys yet.').className).toBe('fb-muted')
        expect(dialog().querySelector('ul')).toBeNull()
    })

    it.each(waysToClose)('is closed by %s, and the focus goes back', async (_, close) => {
        await connect()
        await close()
        expect(screen.queryByRole('dialog')).toBeNull()
        expect(document.activeElement).toBe(button('Connect your agent'))
    })

    it('offers to load the keys again, and can make one without them', async () => {
        server.on('GET agent-keys', 'lost', ok(recorded.agentKeys))
        await connect()
        expect(alerts()).toEqual(['This could not be loaded.Try again'])
        expect(screen.queryByText('No keys yet.')).toBeNull()

        await create('phone')
        expect(blocks()).toHaveLength(3)

        await userEvent.click(button('Try again'))
        expect(document.activeElement).toBe(button('Close', dialog()))
        await settle()
        expect(alerts()).toEqual([])
        expect(keys()).toHaveLength(2)
    })
})

describe('a new key', () => {
    it('is shown once, with what connects an agent', async () => {
        const spies = (['log', 'info', 'warn', 'error', 'debug'] as const).map((level) => vi.spyOn(console, level))
        await connect()
        await userEvent.click(screen.getByLabelText(/^Drafts/))
        await create('phone')

        expect(since()).toEqual(['GET agent-keys', 'POST agent-keys {"name":"phone","level":"drafts"}'])
        expect(name().value).toBe('')
        expect(chosen()).toBe('notes')
        expect(blocks().map((block) => [block.previousSibling, block.className, block.dir, block.parentElement?.previousElementSibling?.outerHTML])).toEqual([
            [null, 'fb-agents__code', 'ltr', '<span class="fb-label">Your key (shown once)</span>'],
            [null, 'fb-agents__code', 'ltr', '<span class="fb-label">Paste into Claude Code</span>'],
            [null, 'fb-agents__code', 'ltr', '<span class="fb-label">Or add to your client\'s MCP config</span>'],
        ])
        expect(blocks().map((block) => block.textContent)).toEqual([issued.plain, issued.command, issued.json])
        expect(blocks().map((block) => block.querySelector('code') !== null)).toEqual([false, true, true])
        expect(keys()[0]).toEqual(['phone', 'Drafts', expect.stringMatching(/^\d seconds? ago · Never used$/)])
        expect(keys()).toHaveLength(3)

        const kept = JSON.stringify([{ ...localStorage }, { ...sessionStorage }, window.history.state, document.cookie, window.location.href, server.addresses])
        expect(kept).not.toContain(issued.plain)
        for (const spy of spies) expect(spy).not.toHaveBeenCalled()
    })

    it('is gone after closing, with what was typed', async () => {
        await connect()
        await create('phone')
        await userEvent.type(name(), 'another')
        await userEvent.click(screen.getByLabelText(/^Send/))
        await userEvent.click(button('Close', dialog()))
        expect(document.body.innerHTML).not.toContain(issued.plain)

        await userEvent.click(button('Connect your agent'))
        await settle()
        expect(blocks()).toEqual([])
        expect(name().value).toBe('')
        expect(chosen()).toBe('notes')
        expect(since().filter((request) => request === 'GET agent-keys')).toHaveLength(2)
    })

    it.each(waysToClose)('is waited for, whatever closes the dialog: %s', async (_, close) => {
        server.hold(CREATE)
        await connect()
        await create('phone')
        await close()
        await server.give(CREATE)
        expect(blocks()[0]?.textContent).toBe(issued.plain)

        await close()
        expect(screen.queryByRole('dialog')).toBeNull()
    })

    it('is not waited for any more when it was not made', async () => {
        server.hold(CREATE)
        await connect()
        await create('phone')
        await server.give(CREATE, 'lost')
        await userEvent.keyboard('{Escape}')
        expect(screen.queryByRole('dialog')).toBeNull()
    })

    it('is made once for two clicks, and by Enter', async () => {
        server.hold(CREATE)
        await connect()
        await userEvent.type(name(), 'phone')
        await userEvent.dblClick(button('Create key'))
        await userEvent.type(name(), '{Enter}')
        await server.give(CREATE)
        expect(since()).toHaveLength(2)

        await userEvent.type(name(), 'tablet{Enter}')
        expect(since()[2]).toBe('POST agent-keys {"name":"tablet","level":"notes"}')
    })

    it('is in the list, also when it was made before the list came', async () => {
        server.hold('GET agent-keys')
        await connect()
        await create('phone')
        expect(since()).toEqual(['GET agent-keys'])

        await server.give('GET agent-keys')
        expect(blocks()).toHaveLength(3)
        expect(keys()).toHaveLength(3)
    })

    it.each<[string, Answer | 'lost', string]>([
        ['the name is missing', { status: 422, body: { message: 'x', errors: { name: ['The name field is required.'] } } }, 'The name field is required.'],
        ['there are too many', { status: 409, body: { message: '', code: 'limit' } }, 'You have 10 keys. Revoke one first.'],
        ['another one is being made', { status: 409, body: { message: '', code: 'busy' } }, 'Try again in a moment.'],
        ['the connection is lost', 'lost', LOST],
        ['the session has ended', { status: 401, body: { message: 'Unauthenticated.' } }, 'Your session has expired. Reload the page and try again.'],
    ])('is not made when %s, and keeps what was chosen', async (_, answer, text) => {
        server.on(CREATE, answer, { status: 201, body: recorded.agentKeysIssued })
        await connect()
        await userEvent.click(screen.getByLabelText(/^Send/))
        await create('phone')

        expect(alerts()).toEqual([text])
        expect(name().nextElementSibling?.className).toBe('fb-error')
        expect(name().nextElementSibling?.textContent).toBe(text)
        expect(name().value).toBe('phone')
        expect(chosen()).toBe('send')
        expect(blocks()).toEqual([])

        await userEvent.click(button('Create key'))
        await settle()
        expect(alerts()).toEqual([])
        expect(blocks()).toHaveLength(3)
    })

    it('says at the level what is wrong with it', async () => {
        server.on(CREATE, { status: 422, body: { message: 'x', errors: { level: ['The selected level is invalid.'] } } })
        await connect()
        await create('phone')

        expect(alerts()).toEqual(['The selected level is invalid.'])
        const error = screen.getByRole('alert')
        expect(error.className).toBe('fb-error')
        expect(error.parentElement).toBe(screen.getByRole('group', { name: 'What this key may do' }))
    })
})

describe('copying', () => {
    const clipboard = (writeText: (text: string) => Promise<void>) => Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText } })
    const copyButtons = () => within(dialog()).getAllByRole('button', { name: /^Cop/ })
    async function copy(which: number): Promise<void> {
        await act(async () => {
            fireEvent.click(copyButtons()[which] as HTMLElement)
            await Promise.resolve()
        })
    }

    it('takes the whole text and says so for two seconds', async () => {
        const writeText = vi.fn(() => Promise.resolve())
        clipboard(writeText)
        await connect()
        await create('phone')
        vi.useFakeTimers()
        await copy(2)
        expect(writeText.mock.calls).toEqual([[issued.json]])
        expect(copyButtons().map((one) => one.textContent)).toEqual(['Copy', 'Copy', 'Copied'])

        act(() => void vi.advanceTimersByTime(1999))
        expect(copyButtons()[2]?.textContent).toBe('Copied')
        act(() => void vi.advanceTimersByTime(1))
        expect(copyButtons()[2]?.textContent).toBe('Copy')
    })

    it.each([
        ['there is no clipboard', () => undefined],
        ['the browser refuses it', () => clipboard(() => Promise.reject(new DOMException('', 'NotAllowedError')))],
    ])('selects the text when %s', async (_, prepare) => {
        prepare()
        await connect()
        await create('phone')
        await copy(0)

        expect(window.getSelection()?.toString()).toBe(issued.plain)
        expect(copyButtons()[0]?.textContent).toBe('Copy')
    })
})

describe('revoking', () => {
    it('asks first, and shows the keys that are left', async () => {
        await connect()
        await revoke('laptop')

        expect(confirm.mock.calls).toEqual([['Revoke this key? An agent using it stops working.']])
        expect(since()).toEqual(['GET agent-keys', `${REVOKE} {}`])
        expect(keys()).toHaveLength(1)
        expect(document.activeElement).toBe(button('Close', dialog()))
    })

    it('does nothing when it is not confirmed', async () => {
        confirm.mockReturnValue(false)
        await connect()
        await revoke('laptop')
        expect(since()).toEqual(['GET agent-keys'])
        expect(keys()).toHaveLength(2)
    })

    it('hides the new key when it is that one', async () => {
        server.on('POST agent-keys/4/revoke', ok(recorded.agentKeys)).on(REVOKE, ok({ data: [issued.key, ...recorded.agentKeysRevoked.data] }))
        await connect()
        await create('phone')
        await revoke('laptop')
        expect(blocks()).toHaveLength(3)

        await revoke('phone')
        expect(blocks()).toEqual([])
        expect(keys()).toHaveLength(2)
    })

    it('leaves the focus where the person has gone meanwhile', async () => {
        server.hold(REVOKE)
        await connect()
        await revoke('laptop')
        await userEvent.click(name())
        await server.give(REVOKE)
        expect(keys()).toHaveLength(1)
        expect(document.activeElement).toBe(name())
    })

    it('says that it was not done', async () => {
        server.on(REVOKE, 'lost', ok(recorded.agentKeysRevoked))
        await connect()
        await revoke('laptop')
        expect(alerts()).toEqual([LOST])
        expect(screen.getByRole('alert').previousElementSibling?.className).toBe('fb-agents__keys')
        expect(keys()).toHaveLength(2)

        await revoke('laptop')
        expect(alerts()).toEqual([])
        expect(keys()).toHaveLength(1)
    })
})
