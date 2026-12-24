// @vitest-environment-options {"url": "https://app.test/feedback-board/kanban"}
import { act, cleanup, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { showPage } from '../../core/fakes'
import { alerts, boardWith, button, columns, draw, open, recorded, reportWith, Server, settle, visit } from './helpers'

const REFUSED = { status: 401, body: { message: 'Unauthenticated.' } }
const key = recorded.agentKeysIssued.data.plain

let server: Server

beforeEach(() => {
    visit('/feedback-board/kanban')
    localStorage.clear()
    server = new Server().on('POST agent-keys', { status: 201, body: recorded.agentKeysIssued })
})

afterEach(() => {
    cleanup()
    vi.unstubAllGlobals()
})

const comment = () => screen.getByLabelText<HTMLTextAreaElement>('Comment')
const status = () => screen.getByLabelText<HTMLSelectElement>('Status').value

async function comeBack(persisted = true): Promise<void> {
    act(() => showPage(persisted))
    await settle()
}

describe('the board in a page that the browser brings back', () => {
    it('is read again with the open report, and keeps a half-written comment', async () => {
        await draw()
        await open(10)
        await userEvent.type(comment(), 'Ask the acc')
        server.on('GET board', boardWith(({ id }) => (id === 10 ? { status: 'in_review' } : {})))
        server.on('GET board/reports/10', reportWith(recorded.waiting, { status: 'in_review' }))

        await comeBack()

        expect(columns()['in_review']).toContain(10)
        expect(status()).toBe('in_review')
        expect(comment().value).toBe('Ask the acc')
    })

    it('shows nothing of the person before when nobody, or somebody else, is signed in by now', async () => {
        await draw()
        await open(10)
        await userEvent.type(comment(), 'Ask the acc')
        server.on('GET board', REFUSED).on('GET board/reports/10', REFUSED)

        await comeBack()

        expect(screen.queryByRole('dialog')).toBeNull()
        expect(columns()).toEqual({})
        expect(alerts()).toEqual(['Your session has expired. Reload the page and try again.Try again'])
        expect(document.body.textContent).not.toContain('second address')
    })

    it('still shows a new agent key to the same person, and to nobody else', async () => {
        await draw()
        await userEvent.click(button('Connect your agent'))
        await settle()
        await userEvent.type(screen.getByLabelText('Key name'), 'My laptop')
        await userEvent.click(button('Create key'))
        await settle()

        await comeBack()
        expect(document.body.textContent).toContain(key)

        server.on('GET board', REFUSED).on('GET agent-keys', REFUSED)
        await comeBack()
        expect(screen.queryByRole('dialog')).toBeNull()
        expect(document.body.textContent).not.toContain(key)
    })

    it('asks for nothing when the page is a new one', async () => {
        await draw()

        await comeBack(false)

        expect(server.asked).toEqual(['GET board'])
    })
})
