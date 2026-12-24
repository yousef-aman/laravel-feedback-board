import { act, cleanup, screen, within } from '@testing-library/react'
import type { UserEvent } from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { ReporterReport } from '../../../../ui/core/contract'
import refusedAnswer from '../../../contract/report-refused-answer.json'
import { data, drawReports, fakeScrolling, FakeServer, loseFocus, refusal, REPLY, REPORTS, row, ROWS, settle } from './helpers'

let server: FakeServer

beforeEach(() => {
    window.history.replaceState(null, '', '/reports?report=8')
    server = new FakeServer()
    fakeScrolling()
})

afterEach(() => {
    cleanup()
    vi.unstubAllGlobals()
})

const ANSWER = 'POST reports/8/answer'
const QUESTION = 'Did this fix the problem?'
const LATE = 'This report has changed since you opened it. This is how it stands now.'
const { asking } = REPORTS

const question = () => screen.queryByRole('region', { name: QUESTION })
const button = (name: string) => within(question() as HTMLElement).getByRole<HTMLButtonElement>('button', { name })
const note = () => screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'What is still wrong? (optional)' })
const reply = () => screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Your reply' })
const status = () => screen.queryByRole('status')
const sent = () => server.asked.filter(({ route }) => route === ANSWER).map(({ body }) => body)

function late(report: ReporterReport = asking) {
    return refusal(409, { ...refusedAnswer, data: report })
}

async function write(user: UserEvent, text: string): Promise<void> {
    await user.click(button('Not yet'))
    await user.type(note(), text)
}

describe('the question', () => {
    it('is asked while the server asks it, before what was reported', async () => {
        await drawReports()

        expect(question()?.className).toBe('fb-panel fb-section')
        expect(within(question() as HTMLElement).getAllByRole('button').map(({ className, textContent }) => [textContent, className])).toEqual([
            ["Yes, it's fixed", 'fb-btn fb-btn--primary'],
            ['Not yet', 'fb-btn'],
        ])
        expect(Array.from(question()?.parentElement?.children ?? [], (child) => child.className)).toEqual(['fb-steps', 'fb-panel fb-section', 'fb-meta', 'fb-section', 'fb-section'])
        expect(status()).toBeNull()
        expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Close' }))
    })

    it('is not asked for a report that needs no answer', async () => {
        window.history.replaceState(null, '', '/reports?report=4')
        await drawReports()

        expect(question()).toBeNull()
        expect(status()).toBeNull()
    })
})

describe('"Yes"', () => {
    it('is sent with the time of the resolution, and thanks where the focus is', async () => {
        server.on(ANSWER, data(REPORTS.answeredYes))
        const user = await drawReports()
        await user.click(button("Yes, it's fixed"))
        await settle()

        expect(sent()).toEqual([{ fixed: true, asked_at: '2026-06-13T15:00:00+00:00' }])
        expect(question()).toBeNull()
        expect(status()?.textContent).toBe('Thank you for telling us.')
        expect(status()?.className).toBe('fb-notice')
        expect(document.activeElement).toBe(status())
    })

    it('is sent once by a double click', async () => {
        const release = server.hold(ANSWER)
        const user = await drawReports()
        await user.dblClick(button("Yes, it's fixed"))

        expect(button("Yes, it's fixed").disabled).toBe(true)
        expect(button('Not yet').disabled).toBe(true)

        await release(data(REPORTS.answeredYes))

        expect(sent()).toHaveLength(1)
    })

    it('is sent once by two clicks before anything is drawn', async () => {
        await drawReports()
        const yes = button("Yes, it's fixed")
        act(() => {
            yes.click()
            yes.click()
        })
        await settle()

        expect(sent()).toHaveLength(1)
    })

    it('is sent again when it was not saved', async () => {
        server.on(ANSWER, refusal(500))
        const user = await drawReports()
        await user.click(button("Yes, it's fixed"))
        await settle()
        const release = server.hold(ANSWER)
        await user.click(button("Yes, it's fixed"))

        expect(screen.queryByRole('alert')).toBeNull()

        await release(data(REPORTS.answeredYes))

        expect(sent()).toHaveLength(2)
        expect(status()?.textContent).toBe('Thank you for telling us.')
    })

    it('can be given again when it was not saved', async () => {
        server.on(ANSWER, refusal(500))
        const user = await drawReports()
        const lost = server.hold(ANSWER)
        await user.click(button("Yes, it's fixed"))
        loseFocus()
        await lost()

        expect(document.activeElement).toBe(button("Yes, it's fixed"))
        expect(within(question() as HTMLElement).getByRole('alert').textContent).toBe('This was not saved. Try again.')
        expect(button("Yes, it's fixed").disabled).toBe(false)

        await user.click(button('Not yet'))

        expect(screen.queryByRole('alert')).toBeNull()
    })

    it('is thanked for later too, without taking the focus', async () => {
        window.history.replaceState(null, '', '/reports?report=3')
        await drawReports()

        expect(status()?.textContent).toBe('Thank you for telling us.')
        expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Close' }))
    })
})

describe('"Not yet"', () => {
    it('asks what is still wrong, with the focus in the note', async () => {
        const user = await drawReports()
        await user.click(button('Not yet'))

        expect(document.activeElement).toBe(note())
        expect(note().className).toBe('fb-textarea')
        expect(within(question() as HTMLElement).getAllByRole('button').map(({ className, textContent }) => [textContent, className])).toEqual([
            ['Send', 'fb-btn fb-btn--primary'],
            ['Cancel', 'fb-btn'],
        ])
    })

    it('goes back without the note', async () => {
        const user = await drawReports()
        await write(user, 'Still broken')
        await user.click(button('Cancel'))

        expect(document.activeElement).toBe(button('Not yet'))

        await user.click(button('Not yet'))

        expect(note().value).toBe('')
        expect(sent()).toEqual([])
    })

    it('reopens the report with the note, in the conversation and in the list', async () => {
        server.on(ANSWER, data(REPORTS.answeredNo))
        const user = await drawReports()
        server.on('GET reports', data(ROWS.map((one) => (one.id === 8 ? { ...one, status: 'in_review', replies: 2, unread: 0, activity_at: '2026-06-15T12:00:00+00:00' } : one))))
        await write(user, 'It works on my computer, not on my phone.')
        await user.click(button('Send'))
        await settle()

        expect(sent()).toEqual([{ fixed: false, asked_at: '2026-06-13T15:00:00+00:00', note: 'It works on my computer, not on my phone.' }])
        expect(question()).toBeNull()
        expect(status()?.textContent).toBe('The report is open again, and the team has been told.')
        expect(document.activeElement).toBe(status())
        expect(Array.from(document.querySelectorAll('.fb-msg'), (message) => message.querySelector('.fb-prose')?.textContent)).toEqual([
            'The button works again. The picture shows the new message.',
            'It works on my computer, not on my phone.',
        ])
        expect(row('"Save" does nothing').querySelector('.fb-badge')?.textContent).toBe('In review')
        expect(row('"Save" does nothing').querySelector('time')?.dateTime).toBe('2026-06-15T12:00:00+00:00')
    })

    it('is sent once by a double click, and the note stays as it is meanwhile', async () => {
        const release = server.hold(ANSWER)
        const user = await drawReports()
        let left = true
        document.addEventListener('submit', (event) => (left = !event.defaultPrevented), { once: true })
        await write(user, 'Still broken')
        await user.dblClick(button('Send'))

        expect(left).toBe(false)
        expect(note().readOnly).toBe(true)
        expect(button('Send').disabled).toBe(true)
        expect(button('Cancel').disabled).toBe(true)

        await release(data(REPORTS.answeredNo))

        expect(sent()).toHaveLength(1)
    })

    it('does not call a report open that was closed after it', async () => {
        server.on(ANSWER, data(REPORTS.answeredNo))
        const closed = { ...REPORTS.answeredNo, status: 'closed', closed_at: '2026-06-15T12:00:00+00:00' }
        server.on('POST reports/8/replies', data({ comment_id: 1, report: closed }, 201))
        const user = await drawReports()
        await user.click(button('Not yet'))
        await user.click(button('Send'))
        await settle()
        await user.type(reply(), 'Never mind')
        await user.click(screen.getByRole('button', { name: 'Send' }))
        await settle()

        expect(document.querySelector('.fb-banner')).not.toBeNull()
        expect(status()).toBeNull()
    })

    it('needs no note', async () => {
        server.on(ANSWER, data(REPORTS.answeredNo))
        const user = await drawReports()
        await write(user, '  ')
        await user.click(button('Send'))
        await settle()

        expect(sent()).toEqual([{ fixed: false, asked_at: '2026-06-13T15:00:00+00:00' }])
    })

    it.each([
        [500, 'This was not saved. Try again.'],
        [429, 'Too many requests in a short time. Wait a minute and try again.'],
        [401, 'Your session has expired. Reload the page and try again.'],
    ])('keeps the note when it was not saved (%i)', async (code, text) => {
        server.on(ANSWER, refusal(code))
        const user = await drawReports()
        await write(user, 'Still broken')
        const lost = server.hold(ANSWER)
        await user.click(button('Send'))
        loseFocus()
        await lost()

        expect(document.activeElement).toBe(button('Send'))
        expect(within(question() as HTMLElement).getByRole('alert').textContent).toBe(text)
        expect(note().value).toBe('Still broken')
        expect(reply().value).toBe('')
        expect(button('Send').disabled).toBe(false)
    })

    it('leaves an unsent reply alone', async () => {
        server.on(ANSWER, data(REPORTS.answeredNo))
        const user = await drawReports()
        await user.type(reply(), 'By the way')
        await write(user, 'Still broken')
        await user.click(button('Send'))
        await settle()

        expect(reply().value).toBe('By the way')
    })
})

describe('a late answer', () => {
    const reopened = { ...asking, status: 'in_progress', asked_at: null } as const

    it('shows how the report stands now, says so, and moves the note to the reply', async () => {
        server.on(ANSWER, late(reopened))
        const user = await drawReports()
        await write(user, 'Still broken')
        await user.click(button('Send'))
        await settle()

        expect(question()).toBeNull()
        expect(status()?.textContent).toBe(LATE)
        expect(status()?.className).toBe('fb-notice fb-notice--warning')
        expect(document.activeElement).toBe(status())
        expect(reply().value).toBe('Still broken')
        expect(screen.getByRole('dialog').querySelector('.fb-slide-over__sub .fb-badge')?.textContent).toBe('In progress')
        expect(row('"Save" does nothing').querySelector('.fb-badge')?.textContent).toBe('In progress')
        expect(server.count('GET reports/8')).toBe(1)
        expect(server.count('GET reports')).toBe(2)
    })

    it('takes the note out of the question', async () => {
        server.on(ANSWER, late())
        const user = await drawReports()
        await write(user, 'Still broken')
        await user.click(button('Send'))
        await settle()

        expect(note().value).toBe('')
        expect(reply().value).toBe('Still broken')
    })

    it('puts the note after a reply that is already there', async () => {
        server.on(ANSWER, late(reopened))
        const user = await drawReports()
        await user.type(reply(), 'By the way')
        await write(user, 'Still broken')
        await user.click(button('Send'))
        await settle()

        expect(reply().value).toBe('By the way\n\nStill broken')
    })

    it('leaves the note in the reply box when a reply went out behind the answer', async () => {
        const answered = server.hold(ANSWER)
        const replied = server.hold('POST reports/8/replies')
        const user = await drawReports()
        await user.type(reply(), 'By the way')
        await write(user, 'Still broken')
        await user.click(button('Send'))
        await user.click(within(reply().closest('form') as HTMLElement).getByRole('button', { name: 'Send' }))
        await answered(late(reopened))
        expect(reply().value).toBe('By the way\n\nStill broken')

        await replied(data({ ...REPLY, report: reopened }, 201))
        expect(server.routes().filter((route) => route.startsWith('POST'))).toEqual([ANSWER, 'POST reports/8/replies'])
        expect(reply().value).toBe('Still broken')
    })

    it('asks about the newer resolution, and says so again when that is late too', async () => {
        server.on(ANSWER, late({ ...asking, asked_at: '2026-06-15T11:30:00+00:00' }))
        const user = await drawReports()
        await write(user, 'Still broken')
        await user.click(button('Send'))
        await settle()
        const first = status()

        expect(first?.nextElementSibling).toBe(question())
        expect(document.activeElement).toBe(first)

        server.on(ANSWER, late({ ...asking, asked_at: '2026-06-15T11:45:00+00:00' }))
        await user.click(button("Yes, it's fixed"))
        await settle()

        expect(sent()[1]).toEqual({ fixed: true, asked_at: '2026-06-15T11:30:00+00:00' })
        expect(status()).not.toBe(first)
        expect(document.activeElement).toBe(status())
        expect(reply().value).toBe('Still broken')

        server.on(ANSWER, data(REPORTS.answeredYes))
        await user.click(button("Yes, it's fixed"))
        await settle()

        expect(screen.getAllByRole('status').map((line) => line.textContent)).toEqual(['Thank you for telling us.'])
    })

    it('stands above the thanks when the answer was given elsewhere', async () => {
        server.on(ANSWER, late(REPORTS.answeredYes))
        const user = await drawReports()
        await user.click(button("Yes, it's fixed"))
        await settle()

        expect(screen.getAllByRole('status').map((line) => line.textContent)).toEqual([LATE, 'Thank you for telling us.'])
        expect(document.activeElement).toBe(screen.getAllByRole('status')[0])
        expect(reply().value).toBe('')
    })
})

describe('a drawer closed before the answer is known', () => {
    it.each([
        [refusal(500), 'This was not saved. Try again.'],
        [late(), LATE],
    ])('says on the page what went wrong, and keeps the note for a reply', async (answer, text) => {
        const release = server.hold(ANSWER)
        const user = await drawReports()
        await write(user, 'Still broken')
        await user.click(button('Send'))
        await user.click(screen.getByRole('button', { name: 'Close' }))
        await release(answer)

        expect(screen.getByRole('alert').textContent).toBe(text)

        await user.click(row('"Save" does nothing'))
        await settle()

        expect(reply().value).toBe('Still broken')
    })
})
