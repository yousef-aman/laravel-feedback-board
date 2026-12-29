import { cleanup, fireEvent, screen, within } from '@testing-library/react'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { alerts, card, draw, ok, recorded, reportWith, Server, settle, visit } from './helpers'

const EDITED = '2026-06-15T11:59:00+00:00'
let server: Server

beforeEach(() => {
    server = new Server()
    visit('/feedback-board/kanban')
})

afterEach(() => {
    cleanup()
    vi.unstubAllGlobals()
})

const open = async (id: number) => {
    fireEvent.click(card(id))
    await settle()
}
const press = async (of: HTMLElement, name: string) => {
    fireEvent.click(within(of).getByRole('button', { name }))
    await settle()
}
const entry = () => screen.getByText('Open your profile, then Addresses.').closest('article') as HTMLElement
const form = () => screen.getByRole('button', { name: 'Save' }).closest('form') as HTMLFormElement
const field = () => within(form()).getByRole<HTMLTextAreaElement>('textbox', { name: /^(Edit|Description)$/ })

it('edits a comment of the developer, and shows the report as the server has it', async () => {
    server.on('GET board/reports/10', ok({ data: recorded.comment.data.report })).on('POST comments/16/edit', ok({ data: { id: 16, body: 'Under Addresses.', format: 'plain', edited_at: EDITED, attachments: [] } }))
    await draw()
    await open(10)
    expect(screen.getAllByRole('button', { name: 'Edit' })).toHaveLength(1)

    await press(entry(), 'Edit')
    fireEvent.change(field(), { target: { value: 'Under Addresses.' } })
    server.on('GET board/reports/10', reportWith(recorded.waiting, { title: 'Read again' }))
    await press(form(), 'Save')

    expect(server.asked.slice(-2)[0]).toBe('POST comments/16/edit {"body":"Under Addresses.","format":"plain","edited_at":null}')
    expect(server.asked.slice(-1)[0]).toBe('GET board/reports/10')
    expect(screen.queryByRole('button', { name: 'Save' })).toBeNull()
    expect(card(10).textContent).toContain('Read again')
})

it('edits a report that the developer sent', async () => {
    const mine = { editable: true, description: 'Where is it?', edited_at: EDITED }
    server.on('GET board/reports/10', reportWith(recorded.waiting, mine)).on('POST reports/10/edit', ok({ data: { id: 10, ...mine } }))
    await draw()
    await open(10)
    const section = screen.getByRole('heading', { name: 'Description' }).closest('section') as HTMLElement
    expect(within(section).getByText('edited')).toBeTruthy()
    await press(section, 'Edit')
    await press(form(), 'Save')

    expect(server.asked.slice(-2)[0]).toBe(`POST reports/10/edit {"title":"How do I add a second address?","description":"Where is it?","format":"plain","edited_at":"${EDITED}"}`)
})

it('tells it on the board when the dialog is closed and the text could not be saved', async () => {
    server.on('GET board/reports/10', ok({ data: recorded.comment.data.report })).on('POST comments/16/edit', 'lost').hold('POST comments/16/edit')
    await draw()
    await open(10)
    await press(entry(), 'Edit')
    fireEvent.change(field(), { target: { value: 'My words' } })
    await press(form(), 'Save')
    fireEvent.keyDown(document, { key: 'Escape' })
    await settle()
    await server.give('POST comments/16/edit')

    expect(alerts()).toEqual(['This was not saved. Try again.'])
    await open(10)
    expect(field().value).toBe('My words')
    expect(alerts()).toEqual(['This was not saved. Try again.'])
})
