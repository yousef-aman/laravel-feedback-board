// @vitest-environment-options {"url": "https://app.test/feedback-board/kanban"}
import { act, cleanup, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { DeveloperReport, FeedComment } from '../../../../ui/core/contract'
import { FakeUpload, file } from '../../core/fakes'
import { alerts, boardConfig, boardWith, button, card, draw, ok, open, recorded, reportWith, Server, settle, visit } from './helpers'

const COMMENT = 'POST board/reports/10/comments'
const LOST = 'This was not saved. Try again.'
const waiting = recorded.waiting.data as unknown as DeveloperReport
const noted: FeedComment = { kind: 'comment', id: 16, role: 'developer', name: 'Dana Reed', internal: false, body: 'Open your profile.', format: 'plain', edited_at: null, editable: true, created_at: null, attachments: [], written_by: null }
const posted = (change: Partial<FeedComment> = {}) => ok({ data: { comment_id: 16, report: { ...waiting, feed: [{ ...noted, ...change }, ...waiting.feed] } } })

let server: Server

beforeEach(() => {
    visit('/feedback-board/kanban')
    localStorage.clear()
    server = new Server().on(COMMENT, posted())
    vi.stubGlobal('URL', Object.assign(URL, { createObjectURL: () => 'blob:1', revokeObjectURL: () => undefined }))
})

afterEach(() => {
    cleanup()
    vi.unstubAllGlobals()
})

const texts = (selector: string, within_: ParentNode = document) => Array.from(within_.querySelectorAll(selector)).map((element) => element.textContent)
const box = () => screen.getByLabelText<HTMLTextAreaElement>('Comment')
const form = () => box().closest('form') as HTMLFormElement
const counts = (id: number) => texts('.fb-card__stat .fb-sr-only', card(id))
const attach = (...files: File[]) => userEvent.upload(screen.getByLabelText('Attach an image'), files)
const isInternal = () => button('Internal note').getAttribute('aria-pressed') === 'true'
/** What the board says of report 10 once the comment is saved. */
const saved = boardWith(({ id }) => (id === 10 ? { replies: 1, attachments: 1, news: null } : {}))

async function send(): Promise<void> {
    await userEvent.click(button('Send'))
    await settle()
}

/** The upload that is on its way gets this answer. */
async function respond(status: number, body: unknown): Promise<void> {
    await act(async () => FakeUpload.last.respond(status, body))
    await settle()
}

describe('the box for a comment', () => {
    it('sends a reply, empties itself, and the feed and the card have it', async () => {
        await draw()
        const dialog = await open(10)
        expect(box().placeholder).toBe('Write a comment… you can paste a screenshot')
        expect(texts('.fb-hint', form())).toEqual(['The reporter sees this and gets notified.'])
        await userEvent.type(box(), 'Open your profile.')
        await send()

        expect(server.asked.slice(2)).toEqual([`${COMMENT} {"body":"Open your profile.","internal":false}`])
        expect(box().value).toBe('')
        expect(texts('article .fb-prose', dialog)).toEqual(['Open your profile.'])
        expect(counts(10)).toEqual(['Comments: 1'])
        expect(alerts()).toEqual([])
    })

    it('sends an internal note, and says who sees it', async () => {
        server.on(COMMENT, posted({ internal: true }))
        await draw()
        await open(10)
        const group = within(screen.getByRole('group', { name: 'Comment type' }))
        const pressed = () => group.getAllByRole('button').map((one) => [one.textContent, one.getAttribute('aria-pressed'), one.className])
        expect(pressed()).toEqual([
            ['Reply to reporter', 'true', 'fb-segmented__btn fb-tint'],
            ['Internal note', 'false', 'fb-segmented__btn fb-segmented__btn--internal'],
        ])
        expect(form().className).toBe('fb-dev-composer')

        await userEvent.type(box(), 'Same as the refund bug')
        await userEvent.click(button('Internal note'))
        expect(pressed()).toEqual([
            ['Reply to reporter', 'false', 'fb-segmented__btn'],
            ['Internal note', 'true', 'fb-segmented__btn fb-segmented__btn--internal'],
        ])
        expect(form().className).toBe('fb-dev-composer fb-dev-composer--internal')
        expect(texts('.fb-hint', form())).toEqual(['Only developers see this; no notification.'])
        await send()

        expect(server.asked[2]).toBe(`${COMMENT} {"body":"Same as the refund bug","internal":true}`)
        expect(counts(10)).toEqual(['Internal notes: 1'])
        // The next one is probably a note too, and never a reply by accident.
        expect(button('Internal note').getAttribute('aria-pressed')).toBe('true')
    })

    it('sends nothing when it is empty, and once for two clicks', async () => {
        await draw()
        await open(10)
        await send()
        expect(alerts()).toEqual(['Write a reply or attach an image.'])

        server.hold(COMMENT)
        await userEvent.type(box(), 'Hello')
        await userEvent.dblClick(button('Send'))
        await server.give(COMMENT)
        expect(server.asked.slice(2)).toHaveLength(1)
        expect(alerts()).toEqual([])
    })

    it.each<[string, Parameters<Server['on']>[1], string]>([
        ['the connection is lost', 'lost', LOST],
        ['the session has ended', { status: 419, body: { message: 'CSRF token mismatch.' } }, 'Your session has expired. Reload the page and try again.'],
        ['the text is too long', { status: 422, body: { message: 'x', errors: { body: ['The text is too long.'] } } }, 'The text is too long.'],
        ['the first try is still running', { status: 409, body: { message: '', code: 'busy' } }, 'Try again in a moment.'],
    ])('keeps the text and its kind when %s', async (_, answer, text) => {
        server.on(COMMENT, answer, posted())
        await draw()
        await open(10)
        await userEvent.click(button('Internal note'))
        await userEvent.type(box(), 'Hello')
        await send()

        expect(alerts()).toEqual([text])
        expect(box().value).toBe('Hello')
        expect(button('Internal note').getAttribute('aria-pressed')).toBe('true')

        await send()
        expect(alerts()).toEqual([])
        expect(box().value).toBe('')
    })

    it('takes no images where none may be sent', async () => {
        await draw(boardConfig({ images: null }))
        await open(10)

        expect(screen.queryByLabelText('Attach an image')).toBeNull()
        expect(button('Send')).toBeTruthy()
    })
})

describe('a comment with images', () => {
    it('is one request for one image, which brings everything', async () => {
        await draw()
        const dialog = await open(10)
        await userEvent.type(box(), 'Open your profile, then Addresses.')
        await attach(file('addresses.png'))
        await send()

        const { url, body } = FakeUpload.last
        expect(url).toBe('https://app.test/feedback-board/api/v1/board/reports/10/comments?guard=web&locale=en&user=USER&signature=SIGNATURE')
        expect([...body.entries()].map(([name, value]) => [name, value instanceof File ? value.name : value])).toEqual([
            ['body', 'Open your profile, then Addresses.'],
            ['internal', '0'],
            ['file', 'addresses.png'],
        ])
        await respond(201, recorded.comment)

        expect(button('Enlarge addresses.png', dialog.querySelector('.fb-feed') as HTMLElement)).toBeTruthy()
        expect(counts(10)).toEqual(['Comments: 1', 'Attachments: 1'])
        expect(server.asked).toEqual(['GET board', 'GET board/reports/10'])
        expect(box().value).toBe('')
    })

    it('is read again after several images, and says when one of them was lost', async () => {
        await draw()
        await open(10)
        await userEvent.click(button('Internal note'))
        await attach(file('one.png'), file('two.png'), file('three.png'))
        server.on('GET board/reports/10', ok({ data: recorded.comment.data.report }))
        await send()
        expect(FakeUpload.last.body.get('internal')).toBe('1')
        await respond(201, recorded.comment)
        expect(FakeUpload.last.url).toContain('/comments/16/attachments?')
        await respond(201, recorded.commentAttachment)
        await respond(500, { message: 'Server Error' })

        expect(FakeUpload.all).toHaveLength(3)
        expect(server.asked).toEqual(['GET board', 'GET board/reports/10', 'GET board/reports/10'])
        expect(texts('.fb-dev-composer > p.fb-error')).toEqual(['Some images could not be saved.'])
        expect(counts(10)).toEqual(['Comments: 1', 'Attachments: 1'])

        // It outlives everything but the next comment.
        await userEvent.click(button('Assign to me'))
        await settle()
        expect(texts('.fb-dev-composer > p.fb-error')).toHaveLength(1)
        await userEvent.type(box(), 'Hello')
        await send()
        expect(texts('.fb-error')).toEqual([])
    })

    it('does not keep other changes waiting, and its answer does not undo them', async () => {
        server.on('POST board/reports/10/priority', ok(recorded.priority))
        await draw()
        await open(10)
        await attach(file('one.png'))
        await send()
        await userEvent.selectOptions(screen.getByLabelText('Priority'), 'high')
        await settle()
        expect(server.asked.slice(2)).toEqual(['POST board/reports/10/priority {"priority":"high"}'])

        // The server made this one before the priority was changed.
        server.on('GET board/reports/10', reportWith({ data: recorded.comment.data.report }, { priority: 'high' }))
        await respond(201, recorded.comment)
        expect(screen.getByLabelText<HTMLSelectElement>('Priority').value).toBe('high')
        expect(texts('.fb-card__prio', card(10))).toEqual(['High'])
        expect(counts(10)).toEqual(['Comments: 1', 'Attachments: 1'])
        expect(server.asked.slice(3)).toEqual(['GET board/reports/10'])
    })

    it.each([
        ['one', [file('one.png')]],
        ['two', [file('one.png'), file('two.png')]],
    ])('goes on when the dialog is closed, and the board is read again after the last image of %s', async (_, images) => {
        await draw()
        await open(10)
        await attach(...images)
        await send()
        await userEvent.keyboard('{Escape}')
        await settle()
        expect(server.asked.slice(2)).toEqual(['GET board'])

        server.on('GET board', saved)
        await respond(201, recorded.comment)
        if (images.length > 1) await respond(201, recorded.commentAttachment)
        expect(server.asked.slice(3)).toEqual(['GET board'])
        expect(counts(10)).toEqual(['Comments: 1', 'Attachments: 1'])
        expect(alerts()).toEqual([])
        expect(screen.queryByRole('dialog')).toBeNull()
    })

    it.each([false, true])('says when one of them was lost although the dialog was closed (opened again: %s)', async (again) => {
        await draw()
        await open(10)
        await attach(file('one.png'), file('two.png'))
        await send()
        await userEvent.keyboard('{Escape}')
        if (again) await open(10)
        server.on('GET board', saved).on('GET board/reports/10', ok({ data: recorded.comment.data.report }))
        await respond(201, recorded.comment)
        await respond(500, { message: 'Server Error' })

        expect(alerts()).toEqual(['Some images could not be saved.'])
        expect(screen.queryByRole('dialog')?.contains(screen.getByRole('alert')) ?? false).toBe(again)
        expect(counts(10)).toEqual(['Comments: 1', 'Attachments: 1'])
    })

    it('says when it is saved but cannot be shown', async () => {
        await draw()
        const dialog = await open(10)
        await userEvent.type(box(), 'Two pictures')
        await attach(file('one.png'), file('two.png'))
        server.on('GET board/reports/10', 'lost', ok({ data: recorded.comment.data.report }))
        await send()
        await respond(201, recorded.comment)
        await respond(201, recorded.commentAttachment)

        expect(box().value).toBe('')
        expect(texts('article .fb-prose', dialog)).toEqual([])
        expect(alerts()).toEqual(['This could not be loaded.Try again'])
        expect(within(dialog).getByRole('alert').nextElementSibling?.className).toBe('fb-feed')

        await userEvent.click(button('Try again', dialog))
        await settle()
        expect(alerts()).toEqual([])
        expect(texts('article .fb-prose', dialog)).toEqual(['Open your profile, then Addresses.'])
        expect(document.activeElement).toBe(button('Close', dialog))
    })
})

describe('what is typed when the dialog closes', () => {
    it('waits there with its kind, and an empty one starts as a reply again', async () => {
        await draw()
        await open(10)
        await userEvent.click(button('Internal note'))
        await userEvent.type(box(), 'Ask the acc')
        await userEvent.keyboard('{Escape}')
        await open(9)
        expect([box().value, isInternal()]).toEqual(['', false])
        await userEvent.keyboard('{Escape}')
        await open(10)
        expect([box().value, isInternal()]).toEqual(['Ask the acc', true])

        await userEvent.clear(box())
        await userEvent.keyboard('{Escape}')
        await open(10)
        expect([box().value, isInternal()]).toEqual(['', false])
        expect(alerts()).toEqual([])
    })

    it('cannot be sent twice while its image is on its way', async () => {
        await draw()
        await open(10)
        await userEvent.type(box(), 'Open your profile, then Addresses.')
        await attach(file('addresses.png'))
        await send()
        await userEvent.keyboard('{Escape}')
        await open(10)
        expect(box().readOnly).toBe(true)
        expect(button('Send').disabled).toBe(true)
        expect(texts('p.fb-hint', form())).toEqual(['Uploading… '])

        server.on('GET board/reports/10', ok({ data: recorded.comment.data.report }))
        await respond(201, recorded.comment)
        expect([box().value, box().readOnly, button('Send').disabled]).toEqual(['', false, false])
        expect(texts('article .fb-prose')).toEqual(['Open your profile, then Addresses.'])
        expect(FakeUpload.all).toHaveLength(1)
    })
})

describe('a comment that fails after the dialog was closed', () => {
    it('is told in the dialog when that was opened again meanwhile, and is still there', async () => {
        server.hold(COMMENT)
        await draw()
        await open(10)
        await userEvent.click(button('Internal note'))
        await userEvent.type(box(), 'Ask the accountant')
        await userEvent.click(button('Send'))
        await userEvent.keyboard('{Escape}')
        await userEvent.click(card(10))
        await server.give(COMMENT, 'lost')
        await settle()

        const dialog = screen.getByRole('dialog')
        expect(alerts()).toEqual([LOST])
        expect(within(dialog).getByRole('alert').className).toBe('fb-notice fb-notice--warning fb-cover__error')
        expect([box().value, isInternal()]).toEqual(['Ask the accountant', true])

        await userEvent.click(button('Send'))
        expect(alerts()).toEqual([])
        await server.give(COMMENT)
        expect(box().value).toBe('')
    })

    it('is told in the dialog also when its image took longer than that', async () => {
        await draw()
        await open(10)
        await userEvent.type(box(), 'Like this')
        await attach(file('one.png'))
        await send()
        await userEvent.keyboard('{Escape}')
        await open(10)
        await respond(500, { message: 'Server Error' })

        expect(alerts()).toEqual([LOST])
        expect(screen.getByRole('dialog').contains(screen.getByRole('alert'))).toBe(true)
        expect([box().value, box().readOnly, button('Send').disabled]).toEqual(['Like this', false, false])
    })

    it('is told on the board also when something was done in another report before that', async () => {
        server.hold(COMMENT).on('POST board/reports/9/priority', ok(recorded.anonymous))
        await draw()
        await open(10)
        await attach(file('one.png'))
        await send()
        await userEvent.keyboard('{Escape}')
        await open(9)
        await respond(500, { message: 'Server Error' })
        await userEvent.selectOptions(screen.getByLabelText('Priority'), 'low')
        await settle()
        await userEvent.keyboard('{Escape}')
        await settle()

        expect(alerts()).toEqual([LOST])
    })

    it('is told on the board, and is there again with its kind', async () => {
        server.hold(COMMENT)
        await draw()
        await open(10)
        await userEvent.click(button('Internal note'))
        await userEvent.type(box(), 'Ask the accountant')
        await userEvent.click(button('Send'))
        await userEvent.keyboard('{Escape}')
        await server.give(COMMENT, 'lost')
        expect(alerts()).toEqual([LOST])

        await open(9)
        expect(box().value).toBe('')
        await userEvent.keyboard('{Escape}')
        await open(10)
        expect(box().value).toBe('Ask the accountant')
        expect(button('Internal note').getAttribute('aria-pressed')).toBe('true')

        await userEvent.click(button('Send'))
        await server.give(COMMENT)
        await userEvent.keyboard('{Escape}')
        await open(10)
        expect(box().value).toBe('')
        expect(button('Internal note').getAttribute('aria-pressed')).toBe('false')
    })
})
