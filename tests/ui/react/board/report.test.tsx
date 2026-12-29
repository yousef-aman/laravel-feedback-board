// @vitest-environment-options {"url": "https://app.test/feedback-board/kanban"}
import { cleanup, fireEvent, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { Status } from '../../../../ui/core/contract'
import { ICONS } from '../../../../ui/core/icons'
import { alerts, arabicConfig, boardConfig, boardWith, button, card, drag, draw, ok, open, recorded, reportWith, Server, settle, visit } from './helpers'

const HIDDEN = 'feedback-board.activity-hidden'

let server: Server

beforeEach(() => {
    visit('/feedback-board/kanban')
    localStorage.clear()
    server = new Server()
})

afterEach(() => {
    cleanup()
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
})

const texts = (selector: string, within_: ParentNode = document) => Array.from(within_.querySelectorAll(selector)).map((element) => element.textContent)
const icon = (element: Element | null) => Object.entries(ICONS).find(([, path]) => path === element?.querySelector('svg path')?.getAttribute('d'))?.[0]
const status = () => screen.getByLabelText<HTMLSelectElement>('Status')

describe('opening a report', () => {
    it('asks for it once, and keeps it in the address', async () => {
        visit('/feedback-board/kanban?signature=a%2Fb')
        await draw()
        const dialog = await open(5)

        expect(server.asked).toEqual(['GET board', 'GET board/reports/5'])
        expect(window.location.search).toBe('?signature=a%2Fb&report=5')
        expect(dialog.getAttribute('aria-modal')).toBe('true')
        expect(dialog.className).toBe('fb-dialog__panel')
        expect(document.getElementById(dialog.getAttribute('aria-labelledby') as string)?.textContent).toBe('Checkout adds the delivery fee twice')
        expect(document.activeElement).toBe(status())
    })

    it.each(['{Enter}', ' '])('works with the key "%s" on a card', async (key) => {
        await draw()
        card(5).focus()
        await userEvent.keyboard(key)
        await settle()

        expect(within(screen.getByRole('dialog')).getByRole('heading', { level: 2 }).textContent).toBe('Checkout adds the delivery fee twice')
    })

    it('happens by itself for the one in the address, in Strict Mode too', async () => {
        visit('/feedback-board/kanban?report=5')
        await draw(boardConfig(), { strict: true })
        await settle()

        expect(screen.getByRole('dialog')).toBeTruthy()
        expect(server.asked).toEqual(['GET board', 'GET board/reports/5'])
    })

    it('shows no dialog before the report is there, and only the one chosen last', async () => {
        server.hold('GET board/reports/5')
        await draw()
        await userEvent.click(card(5))
        await userEvent.click(card(9))
        await userEvent.click(card(7))
        expect(screen.queryByRole('dialog')).toBeNull()

        await server.give('GET board/reports/5')
        await settle()
        expect(within(screen.getByRole('dialog')).getByRole('heading', { level: 2 }).textContent).toBe('إضافة التقويم الهجري إلى الفواتير')
        // Reading a report marks it as read, so the one in between is not asked for.
        expect(server.asked).toEqual(['GET board', 'GET board/reports/5', 'GET board/reports/7'])
        expect(window.location.search).toBe('?report=7')
    })

    it('takes the unread marks from its card', async () => {
        await draw()
        expect(card(8).querySelector('.fb-card__news')).not.toBeNull()
        expect(card(10).querySelector('.fb-card__news--new')).not.toBeNull()
        await open(8)
        expect(card(8).querySelector('.fb-card__news')).toBeNull()
        await userEvent.keyboard('{Escape}')
        await open(10)

        expect(card(10).querySelector('.fb-card__news')).toBeNull()
        expect(server.asked).toEqual(['GET board', 'GET board/reports/8', 'GET board', 'GET board/reports/10'])
    })

    it('brings its card up to date', async () => {
        server.on('GET board/reports/9', reportWith(recorded.anonymous, { title: 'Wrong number', status: 'in_progress', priority: null, assignee: 'Dana Reed', reporter: 'Lena Hart', type: 'bug' }))
        await draw()
        await open(9)

        expect(card(9).closest('.fb-col')?.getAttribute('data-status')).toBe('in_progress')
        expect(texts('.fb-card__chips > *', card(9))).toEqual(['Bug'])
        expect(card(9).querySelector('.fb-card__title')?.textContent).toBe('Wrong number')
        expect(texts('.fb-card__people .fb-sr-only', card(9))).toEqual(['Reporter: Lena Hart', 'Assignee: Dana Reed'])
        expect(server.asked).toHaveLength(2)
    })

    it('opens nothing for a report that does not exist, and forgets it', async () => {
        visit('/feedback-board/kanban?report=999&type=bug')
        server.on('GET board/reports/999', { status: 404, body: { message: 'Not found.' } })
        await draw()
        await settle()

        expect(screen.queryByRole('dialog')).toBeNull()
        expect(alerts()).toEqual([])
        expect(window.location.search).toBe('?type=bug')
        expect(server.asked).toEqual(['GET board', 'GET board/reports/999'])
    })

    it('takes a card away whose report is gone', async () => {
        server.on('GET board/reports/9', { status: 404, body: { message: 'Not found.' } })
        await draw()
        server.on('GET board', ok({ data: { ...recorded.board.data, reports: recorded.board.data.reports.filter(({ id }) => id !== 9) } }))
        await userEvent.click(card(9))
        await settle()

        expect(screen.queryByRole('dialog')).toBeNull()
        expect(card(9)).toBeUndefined()
        expect(window.location.search).toBe('')
    })
})

describe('a report that cannot load', () => {
    it('says so in a dialog, and tries again', async () => {
        server.hold('GET board/reports/5')
        await draw()
        await userEvent.click(card(5))
        await server.give('GET board/reports/5', 'lost')

        const dialog = screen.getByRole('dialog', { name: '#5' })
        expect(alerts()).toEqual(['This could not be loaded.Try again'])
        expect(dialog.contains(document.activeElement)).toBe(true)

        await userEvent.click(button('Try again', dialog))
        expect(screen.getByRole('dialog')).toBe(dialog)
        expect(alerts()).toEqual([])
        expect(document.activeElement).toBe(button('Close', dialog))

        await server.give('GET board/reports/5')
        expect(within(dialog).getByRole('heading', { level: 2 }).textContent).toBe('Checkout adds the delivery fee twice')
        expect(document.activeElement).toBe(status())
        expect(server.asked).toEqual(['GET board', 'GET board/reports/5', 'GET board/reports/5'])
    })

    it('can be closed', async () => {
        server.on('GET board/reports/5', { status: 401, body: { message: 'Unauthenticated.' } })
        await draw()
        await userEvent.click(card(5))
        await settle()
        expect(alerts()[0]).toContain('Your session has expired. Reload the page and try again.')

        await userEvent.click(button('Close'))
        expect(screen.queryByRole('dialog')).toBeNull()
        expect(window.location.search).toBe('')
        expect(document.activeElement).toBe(card(5))
    })
})

describe('closing a report', () => {
    it.each<[string, () => Promise<unknown> | void]>([
        ['the button', () => userEvent.click(button('Close'))],
        ['Escape', () => userEvent.keyboard('{Escape}')],
        ['a click beside the dialog', () => userEvent.click(document.querySelector('.fb-dialog__backdrop') as Element)],
    ])('happens with %s, and gives the focus back to the card', async (_, close) => {
        await draw()
        await open(5)
        await close()

        expect(screen.queryByRole('dialog')).toBeNull()
        expect(window.location.search).toBe('')
        expect(document.activeElement).toBe(card(5))
    })

    it('shows what others did on the board meanwhile', async () => {
        await draw()
        await open(5)
        server.on('GET board', boardWith(({ id }) => (id === 9 ? { status: 'closed', assignee: 'Dana Reed' } : {}), { resolved: 7 }))
        await userEvent.keyboard('{Escape}')
        await settle()

        expect(server.asked).toEqual(['GET board', 'GET board/reports/5', 'GET board'])
        expect(card(9).closest('.fb-col')?.getAttribute('data-status')).toBe('closed')
        expect(screen.getByText(/^Resolved: 7/)).toBeTruthy()
        expect(document.activeElement).toBe(card(5))
    })

    it('gives the focus to the card in its new column too, and to the heading when there is no card', async () => {
        visit('/feedback-board/kanban?report=9&type=bug')
        server.on('GET board/reports/9', reportWith(recorded.anonymous, { status: 'in_progress' }))
        const turned = (to: Status) => boardWith(({ id, status }) => ({ status: id === 9 ? to : status }))
        await draw(boardConfig(), { standalone: true })
        await settle()
        server.on('GET board', turned('in_progress'))
        await userEvent.keyboard('{Escape}')
        await settle()
        expect(document.activeElement).toBe(screen.getByRole('heading', { level: 1 }))

        await userEvent.click(button('All 10'))
        server.on('GET board/reports/9', reportWith(recorded.anonymous, { status: 'declined' }))
        await open(9)
        server.on('GET board', turned('declined'))
        await userEvent.keyboard('{Escape}')
        await settle()
        expect(card(9).closest('.fb-col')?.getAttribute('data-status')).toBe('declined')
        expect(document.activeElement).toBe(card(9))
    })
})

describe('what the dialog shows', () => {
    it('has the title, who sent it and when', async () => {
        await draw()
        const dialog = await open(5)

        expect(dialog.querySelector('.fb-headline .fb-type-icon')?.className).toBe('fb-type-icon fb-type-icon--bug')
        expect(texts('.fb-headline__sub > *', dialog)).toEqual(['#5 · Bug ·', 'Sent by Lena Hart', '1 week ago'])
        expect(dialog.querySelector('.fb-headline__sub bdi')?.textContent).toBe('Lena Hart')
        expect(dialog.querySelector('.fb-headline__sub time')?.getAttribute('datetime')).toBe('2026-06-08T09:12:00+00:00')
        expect(dialog.querySelector('.fb-headline__title')?.getAttribute('dir')).toBe('auto')
        // It would be a second banner of the page.
        expect(dialog.querySelector('header')).toBeNull()
    })

    it('has the status, the priority and the people', async () => {
        await draw()
        const dialog = await open(5)

        const priority = screen.getByLabelText<HTMLSelectElement>('Priority')
        expect(status().value).toBe('in_progress')
        expect(texts('option', status())).toEqual(['New', 'In review', 'In progress', 'Resolved', 'Closed', 'Declined'])
        expect(priority.value).toBe('urgent')
        expect(texts('option', priority)).toEqual(['No priority', 'Low', 'Medium', 'High', 'Urgent'])
        expect(texts('.fb-prop__label', dialog)).toEqual(['Priority', 'Assignee', 'Reporter', 'Due date', 'Members', 'Labels'])
        expect(texts('.fb-prop__who > *', dialog).slice(0, 5)).toEqual(['D', 'Dana Reed', 'Unassign', 'L', 'Lena Hart'])
    })

    it('says so when there is no priority, nobody is on it, and nobody is known', async () => {
        await draw()
        const dialog = await open(9)

        expect(texts('.fb-prop__who > *', dialog)).toEqual(['Unassigned', 'Assign to me', 'Someone', 'None', 'Edit', 'None', 'Edit', 'None', 'Edit'])
        expect(texts('.fb-headline__sub > *', dialog)).toEqual(['#9 · Other ·', 'Sent by Someone', '16 hours ago'])
        await userEvent.keyboard('{Escape}')
        await open(10)
        expect(screen.getByLabelText<HTMLSelectElement>('Priority').value).toBe('')
    })

    it('has the cover, and a flat bar without one', async () => {
        await draw()
        const dialog = await open(5)
        expect(dialog.querySelector('.fb-cover')?.className).toBe('fb-cover')
        expect(dialog.querySelector('.fb-cover > .fb-thumb img')?.getAttribute('src')).toBe('https://app.test/feedback-board/attachments/1')

        await userEvent.keyboard('{Escape}')
        const other = await open(9)
        expect(other.querySelector('.fb-cover')?.className).toBe('fb-cover fb-cover--empty')
        expect(other.querySelector('.fb-cover .fb-thumb')).toBeNull()
    })

    it.each([
        [3, 'Confirmed by the reporter', 'success'],
        [4, 'Not fixed yet', 'warning'],
    ])('has the answer of the reporter of #%i', async (id, text, color) => {
        await draw()
        const dialog = await open(id)

        expect(dialog.querySelector('.fb-cover__bar .fb-cover__answer')?.innerHTML).toBe(`<span class="fb-badge fb-badge--${color}">${text}</span>`)
    })

    it('has the description as it was written, or says that there is none', async () => {
        await draw()
        const dialog = await open(5)
        const section = () => screen.getByRole('heading', { name: 'Description' }).closest('section') as HTMLElement
        expect(section().querySelector('.fb-prose')?.textContent).toBe('Two lines say delivery.\n\nI paid 40 instead of 20.')
        expect(icon(section())).toBe('queue-list')
        expect(dialog.querySelector('.fb-dialog__main')?.contains(section())).toBe(true)

        await userEvent.keyboard('{Escape}')
        await open(10)
        expect(section().querySelector('.fb-prose')?.textContent).toBe('No description.')
    })

    it('has every file: images to look at, the others to download', async () => {
        await draw()
        const dialog = await open(5)
        const files = Array.from(dialog.querySelectorAll('.fb-gallery__item'))

        expect(screen.getByRole('heading', { name: 'Attachments · 6' })).toBeTruthy()
        expect(texts('.fb-gallery__name', dialog)).toEqual(['checkout.png', 'receipt.pdf', 'pick-up.jpg', 'totals.png', 'queue.log', 'steps.txt'])
        expect(files.map((file) => file.firstElementChild?.className)).toEqual(['fb-thumb', 'fb-gallery__file', 'fb-thumb', 'fb-thumb', 'fb-gallery__file', 'fb-gallery__file'])
        const receipt = within(dialog).getByRole<HTMLAnchorElement>('link', { name: 'Download receipt.pdf' })
        expect(receipt.href).toBe('https://app.test/feedback-board/attachments/2')
        expect(files[5]?.querySelector('time')?.textContent).toBe('1 hour ago')
    })

    it('has no gallery and no context where there is none', async () => {
        await draw()
        const dialog = await open(10)

        expect(dialog.querySelector('.fb-gallery')).toBeNull()
        expect(dialog.querySelector('details')).toBeNull()
    })

    it('has the technical context, closed, with links only to web pages', async () => {
        await draw()
        const dialog = await open(5)
        const context = dialog.querySelector('details') as HTMLDetailsElement

        expect(context.open).toBe(false)
        expect(context.querySelector('summary')?.textContent).toBe('Technical context')
        expect(texts('dt', context)).toEqual(['Page', 'Browser', 'Language', 'Route', 'Code', 'Frontend file', 'App version'])
        expect(texts('dd', context)[4]).toBe('app/Http/Controllers/CheckoutController.php:42')
        const page = context.querySelector('a') as HTMLAnchorElement
        expect([page.href, page.target, page.rel, page.dir]).toEqual(['https://app.test/checkout?step=3&coupon=JUNE', '_blank', 'noopener noreferrer', 'ltr'])
        expect(context.querySelectorAll('a')).toHaveLength(1)

        await userEvent.keyboard('{Escape}')
        const other = await open(9)
        expect(texts('dd', other)).toEqual(['javascript:alert(1)'])
        expect(other.querySelector('dd a')).toBeNull()
    })

    it('has the pull request', async () => {
        await draw()
        const dialog = await open(5)
        const link = within(dialog).getByRole<HTMLAnchorElement>('link', { name: 'https://github.com/acme/shop/pull/128' })

        expect(link.parentElement?.textContent).toBe('Pull request: https://github.com/acme/shop/pull/128')
        expect([link.target, link.rel, link.dir]).toEqual(['_blank', 'noopener noreferrer', 'ltr'])
        await userEvent.keyboard('{Escape}')
        expect(within(await open(7)).queryByText(/Pull request/)).toBeNull()
    })

    it('never makes a link of an address that runs something', async () => {
        server.on('GET board/reports/9', reportWith(recorded.anonymous, { context: [{ field: 'page_url', value: 'x', href: 'javascript:alert(1)' }], pull_request: 'javascript:alert(2)' }))
        await draw()
        const dialog = await open(9)

        expect(dialog.querySelector('a[href^="javascript"]')).toBeNull()
        expect(texts('dd', dialog)).toEqual(['x'])
    })

    it('shows an image in full size, and comes back to the report', async () => {
        await draw()
        const dialog = await open(5)
        const thumb = button('Enlarge totals.png', dialog.querySelector('.fb-gallery') as HTMLElement)
        await userEvent.click(thumb)

        const preview = screen.getByRole('dialog', { name: 'Image preview' })
        expect(preview.querySelector('img')?.getAttribute('src')).toBe('https://app.test/feedback-board/attachments/4')
        expect(dialog.contains(preview)).toBe(false)

        await userEvent.keyboard('{Escape}')
        expect(screen.getAllByRole('dialog')).toEqual([dialog])
        expect(document.activeElement).toBe(thumb)
    })
})

describe('the feed', () => {
    it('has comments and activities, the newest first', async () => {
        await draw()
        const dialog = await open(5)
        const feed = dialog.querySelector('.fb-dialog__side .fb-feed') as HTMLElement

        expect(screen.getByRole('complementary', { name: 'Comments and activity' }).contains(feed)).toBe(true)
        expect(Array.from(feed.children).map((entry) => entry.className)).toEqual([
            'fb-entry',
            'fb-entry',
            'fb-entry fb-entry--internal',
            ...Array.from({ length: 3 }, () => 'fb-entry fb-entry--activity'),
            'fb-entry fb-entry--internal',
            'fb-entry',
            'fb-entry',
            ...Array.from({ length: 5 }, () => 'fb-entry fb-entry--activity'),
        ])
        expect(texts('.fb-entry__name', feed)).toEqual(['عمر الزهراني', 'Dana Reed', 'عمر الزهراني', 'Dana Reed', 'Lena Hart', 'AI assistant'])
        expect(Array.from(feed.querySelectorAll('.fb-role')).map((role) => [role.textContent, role.className])).toEqual([
            ['Support team', 'fb-role fb-role--team fb-tint'],
            ['Support team', 'fb-role fb-role--team fb-tint'],
            ['AI assistant', 'fb-role fb-role--team fb-tint'],
            ['Support team', 'fb-role fb-role--team fb-tint'],
            ['Reporter', 'fb-role'],
            ['AI assistant', 'fb-role fb-role--team fb-tint'],
        ])
        expect(texts('.fb-lock-tag', feed)).toEqual(['Internal · hidden from the reporter', 'Internal · hidden from the reporter'])
        expect(texts('article time', feed)[0]).toBe('1 hour ago')
    })

    it('has the text of a person as it is, and the Markdown of an assistant', async () => {
        await draw()
        const [, , found, noted] = (await open(5)).querySelectorAll<HTMLElement>('.fb-entry')

        expect(within(found as HTMLElement).getByRole('table')).toBeTruthy()
        expect(within(found as HTMLElement).getByRole<HTMLAnchorElement>('link', { name: 'the ledger' }).href).toBe('https://docs.acme.test/ledger')
        expect(noted?.className).toBe('fb-entry fb-entry--activity')
        expect(document.querySelectorAll('.fb-entry')[6]?.querySelector('.fb-prose')?.textContent).toBe('Same cause as the refund bug. Leave the amount out of the reply.')
    })

    it('has the files of a comment, and no empty line for a comment without text', async () => {
        const feed = recorded.asking.data.feed.map((entry) => ('body' in entry ? { ...entry, body: ' ' } : entry))
        server.on('GET board/reports/8', ok({ data: { ...recorded.asking.data, feed } }))
        await draw()
        const internal = (await open(5)).querySelectorAll<HTMLElement>('.fb-entry')[6] as HTMLElement
        expect(button('Enlarge totals.png', internal).closest('.fb-thumbs')).toBeTruthy()
        expect(internal.querySelector<HTMLAnchorElement>('.fb-doc-links a.fb-doc-link')?.href).toBe('https://app.test/feedback-board/attachments/5')

        await userEvent.keyboard('{Escape}')
        const [sent] = (await open(8)).querySelectorAll<HTMLElement>('article')
        expect(Array.from(sent?.querySelector('.fb-entry__text')?.children ?? []).map((element) => element.className)).toEqual(['fb-thumbs'])
    })

    it('says whose agent wrote a reply', async () => {
        await draw()
        await open(8)

        expect(texts('.fb-entry__head > .fb-muted')).toEqual(["Written by \u2068عمر الزهراني\u2069's agent (\u2068laptop\u2069)"])
    })

    it('tells what happened in sentences, with every name on its own', async () => {
        await draw()
        await open(5)
        expect(texts('.fb-entry__sentence')).toEqual([
            '\u2068Dana Reed\u2069 added \u2068عمر الزهراني\u2069',
            '\u2068Dana Reed\u2069 set the due date to Jun 14, 2026',
            '\u2068Dana Reed\u2069 moved the report from “In review” to “In progress”',
            '\u2068Dana Reed\u2069 moved the report from “New” to “In review”',
            '\u2068عمر الزهراني\u2069 assigned the report to \u2068Dana Reed\u2069',
            '\u2068Dana Reed\u2069 changed the priority to “Urgent”',
            '\u2068Dana Reed\u2069 changed the type to “Bug”',
            '\u2068Lena Hart\u2069 created the report',
        ])
        expect(document.querySelector('.fb-entry--activity')?.textContent).toMatch(/عمر الزهراني\u2069 · 1 week ago$/)

        await userEvent.keyboard('{Escape}')
        await open(4)
        expect(texts('.fb-entry__sentence').slice(0, 5)).toEqual([
            '\u2068Dana Reed\u2069 removed \u2068عمر الزهراني\u2069',
            '\u2068Dana Reed\u2069 removed the due date',
            '\u2068Dana Reed\u2069 cleared the priority',
            '\u2068Dana Reed\u2069 removed the assignee',
            '\u2068Lena Hart\u2069 said the problem is not fixed yet',
        ])

        await userEvent.keyboard('{Escape}')
        await open(3)
        expect(texts('.fb-entry__sentence')[0]).toBe('\u2068Lena Hart\u2069 confirmed the fix')
        await userEvent.keyboard('{Escape}')
        await open(9)
        expect(texts('.fb-entry__sentence')[1]).toBe('Someone created the report')
    })

    it('tells it from right to left where the language does', async () => {
        const arabic = arabicConfig({
            'detail.side_title': 'التعليقات والنشاط',
            'status.in_review': 'قيد المراجعة',
            'status.in_progress': 'قيد التنفيذ',
            'activity.sentence.status_changed': 'نقل :actor البلاغ من «:from» إلى «:to»',
            'activity.sentence.assigned': 'أسند :actor البلاغ إلى :assignee',
        })
        await draw(arabic)
        const dialog = await open(5)

        expect(dialog.querySelector('.fb-detail')?.getAttribute('dir')).toBe('rtl')
        expect(screen.getByRole('complementary', { name: 'التعليقات والنشاط' }).contains(dialog.querySelector('.fb-feed'))).toBe(true)
        const sentences = texts('.fb-entry__sentence')
        expect(sentences[2]).toBe('نقل \u2068Dana Reed\u2069 البلاغ من «قيد المراجعة» إلى «قيد التنفيذ»')
        expect(sentences[4]).toBe('أسند \u2068عمر الزهراني\u2069 البلاغ إلى \u2068Dana Reed\u2069')
    })

    it('tells the rare ones too', async () => {
        const base = { kind: 'activity', actor: 'Dana Reed', from: null, to: null, assignee: null, created_at: null } as const
        server.on(
            'GET board/reports/9',
            reportWith(recorded.anonymous, {
                feed: [
                    { ...base, id: 1, action: 'status_changed', to: 'closed' },
                    { ...base, id: 2, action: 'assigned' },
                    { ...base, id: 3, action: 'type_changed', to: 'idea' },
                    { ...base, id: 4, action: 'priority_changed', to: 'toString' },
                    { ...base, id: 5, action: 'due_changed' },
                    { ...base, id: 6, action: 'member_removed', assignee: 'Omar' },
                ],
            }),
        )
        await draw()
        const dialog = await open(9)

        expect(texts('.fb-entry__sentence', dialog)).toEqual([
            '\u2068Dana Reed\u2069 moved the report to “Closed”',
            '\u2068Dana Reed\u2069 assigned the report to Someone',
            '\u2068Dana Reed\u2069 changed the type to “idea”',
            '\u2068Dana Reed\u2069 cleared the priority',
            '\u2068Dana Reed\u2069 removed the due date',
            '\u2068Dana Reed\u2069 removed \u2068Omar\u2069',
        ])
        expect(dialog.querySelector('.fb-entry--activity')?.textContent).not.toContain(' · ')
    })

    it('says when there is nothing', async () => {
        server.on('GET board/reports/9', reportWith(recorded.anonymous, { feed: [] }))
        await draw()
        const dialog = await open(9)

        expect(dialog.querySelector('.fb-feed')?.innerHTML).toBe('<p class="fb-muted">No comments yet.</p>')
    })
})

describe('the switch for activities', () => {
    const sentences = () => document.querySelectorAll('.fb-entry--activity').length

    it('hides them and remembers it', async () => {
        await draw()
        const dialog = await open(5)
        await userEvent.click(button('Hide activity', dialog))
        expect(sentences()).toBe(0)
        expect(dialog.querySelectorAll('article')).toHaveLength(6)
        expect(localStorage.getItem(HIDDEN)).toBe('1')

        await userEvent.keyboard('{Escape}')
        await open(7)
        expect(sentences()).toBe(0)
        await userEvent.click(button('Show activity'))
        expect(sentences()).toBe(4)
        expect(localStorage.getItem(HIDDEN)).toBe('0')
        expect(document.activeElement).toBe(button('Hide activity'))
    })

    it('works where nothing can be stored', async () => {
        const refuse = () => {
            throw new DOMException('The operation is insecure.', 'SecurityError')
        }
        vi.spyOn(window, 'localStorage', 'get').mockImplementation(refuse)
        await draw()
        await open(5)
        expect(sentences()).toBe(8)

        await userEvent.click(button('Hide activity'))
        expect(sentences()).toBe(0)
        await userEvent.click(button('Show activity'))
        expect(sentences()).toBe(8)
    })
})

describe('a card that is dragged while its report opens', () => {
    it('is up to date in the dialog too', async () => {
        server.hold('GET board/reports/10').on('POST board/moves', ok(recorded.boardMoved))
        await draw()
        await userEvent.click(card(10))
        await drag(10, 'in_review')
        await server.give('GET board/reports/10')
        await waitFor(() => expect(status().value).toBe('new'))
        expect(server.asked.slice(1)).toEqual(['GET board/reports/10', 'POST board/moves {"report":10,"status":"in_review","shown":"new","above":null,"below":7}', 'GET board/reports/10'])

        await server.give('GET board/reports/10', reportWith(recorded.waiting, { status: 'in_review' }))
        expect(status().value).toBe('in_review')
        expect(card(10).closest('.fb-col')?.getAttribute('data-status')).toBe('in_review')
    })

    it('is asked for once when the report was opened after the drop', async () => {
        server.hold('POST board/moves').on('POST board/moves', ok(recorded.boardMoved)).on('GET board/reports/10', reportWith(recorded.waiting, { status: 'in_review' }))
        await draw()
        await drag(10, 'in_review')
        fireEvent.click(card(10))
        await server.give('POST board/moves')
        await settle()

        expect(status().value).toBe('in_review')
        expect(server.asked.filter((request) => request === 'GET board/reports/10')).toHaveLength(1)
    })
})
