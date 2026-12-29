import { cleanup, screen, within } from '@testing-library/react'
import type { UserEvent } from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { ReporterReport, StringTree, TimeTable } from '../../../../ui/core/contract'
import arabicTimes from '../../../../resources/time/ar.json'
import { reportsScreenConfig } from '../helpers'
import { data, drawReports, FakeServer, REPORTS, ROWS } from './helpers'

let server: FakeServer

beforeEach(() => {
    server = new FakeServer()
})

afterEach(() => {
    cleanup()
    vi.unstubAllGlobals()
})

async function openReport(report: ReporterReport, config = {}): Promise<{ user: UserEvent; drawer: HTMLElement }> {
    window.history.replaceState(null, '', `/reports?report=${report.id}`)
    server.on(`GET reports/${report.id}`, data(report))
    const user = await drawReports({ config })

    return { user, drawer: screen.getByRole('dialog') }
}

const texts = (elements: Iterable<Element>) => Array.from(elements, (element) => element.textContent)
const messages = () => Array.from(document.querySelectorAll<HTMLElement>('.fb-msg'))

describe('the head', () => {
    it('has the type, title, number and status', async () => {
        const { drawer } = await openReport(REPORTS.asking)
        const heading = within(drawer).getByRole('heading', { level: 2 })

        expect(heading.textContent).toBe('"Save" does nothing <script>alert(\'x\')</script>')
        expect(heading.getAttribute('dir')).toBe('auto')
        expect(drawer.getAttribute('aria-labelledby')).toBe(heading.id)
        expect(drawer.querySelector('.fb-slide-over__head > .fb-type-icon--bug')).not.toBeNull()
        expect(texts(drawer.querySelectorAll('.fb-slide-over__sub > span'))).toEqual(['#8 · Bug', 'Resolved'])
        expect(drawer.querySelector('script')).toBeNull()
    })
})

describe('the progress', () => {
    it.each([
        ['new', ['step', 'false', 'false', 'false'], ['fb-step fb-step--current', 'fb-step', 'fb-step', 'fb-step']],
        ['in_review', ['false', 'step', 'false', 'false'], ['fb-step fb-step--done', 'fb-step fb-step--current', 'fb-step', 'fb-step']],
        ['in_progress', ['false', 'false', 'step', 'false'], ['fb-step fb-step--done', 'fb-step fb-step--done', 'fb-step fb-step--current', 'fb-step']],
        ['resolved', ['false', 'false', 'false', 'step'], ['fb-step fb-step--done', 'fb-step fb-step--done', 'fb-step fb-step--done', 'fb-step fb-step--done']],
    ] as const)('shows how far a report is: %s', async (status, current, classes) => {
        await openReport({ ...REPORTS.waiting, status })
        const steps = within(screen.getByRole('list', { name: 'Report progress' })).getAllByRole('listitem')

        expect(texts(steps)).toEqual(['New', 'In review', 'In progress', 'Resolved'])
        expect(steps.map((step) => step.getAttribute('aria-current'))).toEqual(current)
        expect(steps.map((step) => step.className)).toEqual(classes)
        expect(document.querySelector('.fb-banner')).toBeNull()
    })

    it.each([
        ['closed', REPORTS.closed, 'This report was closed 1 month ago', 'fb-notice fb-banner'],
        ['declined', REPORTS.declined, 'This report was declined 1 month ago', 'fb-notice fb-banner fb-notice--danger'],
    ] as const)('says when a report was %s in its place', async (_status, report, text, className) => {
        const { drawer } = await openReport(report)
        const banner = drawer.querySelector('.fb-banner')

        expect(banner?.textContent).toBe(text)
        expect(banner?.className).toBe(className)
        expect(banner?.querySelector('time')?.dateTime).toBe(report.closed_at)
        expect(screen.queryByRole('list', { name: 'Report progress' })).toBeNull()
    })
})

describe('what was reported', () => {
    it('shows when and where, the description and the files', async () => {
        const { drawer } = await openReport(REPORTS.conversation)
        const description = within(drawer).getByRole('heading', { name: 'Description' }).closest('section') as HTMLElement

        expect(texts(drawer.querySelectorAll('.fb-meta > span'))).toEqual(['Sent 1 week ago', 'https://app.test/checkout?step=3&coupon=JUNE'])
        expect(drawer.querySelector('.fb-meta__url')?.getAttribute('dir')).toBe('ltr')
        expect(description.querySelector('.fb-prose')?.textContent).toBe('Two lines say delivery.\n\nI paid 40 instead of 20.')
        expect(description.querySelector('.fb-prose')?.getAttribute('dir')).toBe('auto')
        expect(within(description).getByRole('button', { name: 'Enlarge checkout.png' }).querySelector('img')?.src).toBe('https://app.test/feedback-board/attachments/1')
        expect(within(description).getByRole('link', { name: 'receipt.pdf' }).getAttribute('href')).toBe('https://app.test/feedback-board/attachments/2')
    })

    it('says that there is no description, and no page when there was none', async () => {
        const { drawer } = await openReport(REPORTS.waiting)

        expect(drawer.querySelector('.fb-prose')?.textContent).toBe('No description.')
        expect(drawer.querySelectorAll('.fb-meta > span')).toHaveLength(1)
        expect(drawer.querySelector('.fb-thumbs, .fb-doc-links')).toBeNull()
    })
})

describe('the conversation', () => {
    it('says who wrote what and when', async () => {
        await openReport(REPORTS.conversation)

        expect(texts(document.querySelectorAll('.fb-msg__author'))).toEqual(['AI assistant', 'You', 'Support team', 'Support team'])
        expect(messages().map((message) => message.className)).toEqual(['fb-msg fb-msg--theirs', 'fb-msg fb-msg--mine', 'fb-msg fb-msg--theirs', 'fb-msg fb-msg--theirs'])
        expect(messages().map((message) => message.querySelector('.fb-msg__bubble')?.className)).toEqual([
            'fb-msg__bubble fb-tint',
            'fb-msg__bubble',
            'fb-msg__bubble fb-tint',
            'fb-msg__bubble fb-tint',
        ])
        expect(texts(document.querySelectorAll('.fb-msg__who time'))).toEqual(['1 week ago', '1 week ago', '19 hours ago', '1 hour ago'])
        expect(messages()[1]?.querySelector('.fb-prose')?.textContent).toBe('It also happens with pick-up.')
    })

    it('draws the Markdown of the assistant', async () => {
        await openReport(REPORTS.conversation)

        expect(messages()[0]?.querySelector('.fb-md strong')?.textContent).toBe('delivery')
        expect(messages()[0]?.querySelectorAll('.fb-md li')).toHaveLength(2)
    })

    it('marks the replies of the team since the last reading as new', async () => {
        await openReport(REPORTS.conversation)

        expect(messages().map((message) => message.querySelector('.fb-new')?.textContent)).toEqual([undefined, undefined, undefined, 'New'])
    })

    it('marks nothing as new without an earlier reading, and never what a reporter wrote', async () => {
        await openReport({ ...REPORTS.conversation, read_before: null })

        expect(document.querySelector('.fb-new')).toBeNull()

        cleanup()
        await openReport({ ...REPORTS.conversation, read_before: '2026-06-08T09:59:59+00:00' })

        expect(messages().map((message) => message.querySelector('.fb-new') !== null)).toEqual([true, false, true, true])
    })

    it('shows the files of a message, and no text where there is none', async () => {
        const [, , , last] = REPORTS.conversation.comments
        const picture = REPORTS.conversation.attachments[0]
        await openReport({ ...REPORTS.conversation, comments: [{ ...last, body: '', attachments: [...(last?.attachments ?? []), picture] }] as ReporterReport['comments'] })
        const bubble = messages()[0]?.querySelector('.fb-msg__bubble') as HTMLElement

        expect(Array.from(bubble.children, (child) => child.className)).toEqual(['fb-thumbs', 'fb-doc-links'])
        expect(within(bubble).getByRole('link', { name: 'steps.txt' })).not.toBeNull()
    })

    it('says that a reply is still to come', async () => {
        const { drawer } = await openReport(REPORTS.waiting)

        expect(drawer.querySelector('.fb-waiting')?.textContent).toBe("No reply yet. We'll notify you when someone replies.")
        expect(drawer.querySelector('.fb-chat')).toBeNull()
    })

    it('enlarges a picture; Escape closes it before the report', async () => {
        const { user } = await openReport(REPORTS.conversation)
        const thumb = screen.getByRole('button', { name: 'Enlarge pick-up.jpg' })
        await user.click(thumb)

        expect(screen.getByRole('dialog', { name: 'Image preview' }).querySelector('.fb-lightbox__name')?.textContent).toBe('pick-up.jpg')

        await user.keyboard('{Escape}')

        expect(screen.queryByRole('dialog', { name: 'Image preview' })).toBeNull()
        expect(screen.getByRole('dialog').querySelector('h2')?.textContent).toBe('Checkout adds the delivery fee twice')
        expect(document.activeElement).toBe(thumb)

        await user.keyboard('{Escape}')

        expect(screen.queryByRole('dialog')).toBeNull()
    })
})

describe('an Arabic page', () => {
    it('takes direction, words and times from the configuration', async () => {
        const strings: StringTree = {
            ...reportsScreenConfig().strings,
            status: { in_review: 'قيد المراجعة' },
            type: { feature: 'اقتراح' },
            item: { you: 'أنت', sent_at: 'أُرسل :time' },
            role: { developer: 'فريق الدعم' },
        }
        server.on('GET reports', data([{ ...ROWS[0], id: 7, type: 'feature', status: 'in_review', title: REPORTS.suggestion.title }]))
        const { drawer } = await openReport(REPORTS.suggestion, { dir: 'rtl', locale: 'ar', time: arabicTimes as TimeTable, strings })

        expect(document.querySelector('.fb-reports')?.getAttribute('dir')).toBe('rtl')
        expect(drawer.querySelector('.fb-item')?.getAttribute('dir')).toBe('rtl')
        expect(document.querySelector('.fb-row__ref')?.textContent).toBe('#7 · اقتراح')
        expect(document.querySelector('.fb-row__time')?.textContent).toBe('منذ ساعة')
        expect(texts(drawer.querySelectorAll('.fb-slide-over__sub > span'))).toEqual(['#7 · اقتراح', 'قيد المراجعة'])
        expect(drawer.querySelector('.fb-meta > span')?.textContent).toBe('أُرسل منذ 4 أيام')
        expect(texts(drawer.querySelectorAll('.fb-msg__author'))).toEqual(['فريق الدعم', 'أنت'])
    })
})
