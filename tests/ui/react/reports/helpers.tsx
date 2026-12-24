import { act, render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { UserEvent } from '@testing-library/user-event'
import { StrictMode } from 'react'
import { vi } from 'vitest'
import type { PostedComment, ReporterReport, ReportRow, ReportsScreenConfig } from '../../../../ui/core/contract'
import { MyReports } from '../../../../ui/react/reports/MyReports'
import { SurfaceContext } from '../../../../ui/react/Surface'
import answeredNo from '../../../contract/report-answered-no.json'
import answeredYes from '../../../contract/report-answered-yes.json'
import asking from '../../../contract/report-asking.json'
import closed from '../../../contract/report-closed.json'
import confirmed from '../../../contract/report-confirmed.json'
import conversation from '../../../contract/report-conversation.json'
import declined from '../../../contract/report-declined.json'
import reopened from '../../../contract/report-reopened.json'
import reply from '../../../contract/report-reply.json'
import suggestion from '../../../contract/report-suggestion.json'
import waiting from '../../../contract/report-waiting.json'
import list from '../../../contract/reports.json'
import { reportsScreenConfig } from '../helpers'

const API = '/feedback-board/api/v1/'

/** What the server answered at 2026-06-15 12:00 UTC to the reporter of the recorded scenario. */
export const ROWS = list.data as ReportRow[]
export const REPORTS = {
    answeredNo: answeredNo.data as ReporterReport,
    answeredYes: answeredYes.data as ReporterReport,
    asking: asking.data as ReporterReport,
    closed: closed.data as ReporterReport,
    confirmed: confirmed.data as ReporterReport,
    conversation: conversation.data as ReporterReport,
    declined: declined.data as ReporterReport,
    reopened: reopened.data as ReporterReport,
    suggestion: suggestion.data as ReporterReport,
    waiting: waiting.data as ReporterReport,
}
export const REPLY = reply.data as PostedComment<ReporterReport>

type Answer = { status: number; body: unknown } | 'lost'

interface Asked {
    route: string
    url: URL
    headers: Record<string, string>
    body: unknown
}

export function data(value: unknown, status = 200): Answer {
    return { status, body: { data: value } }
}

export function refusal(status: number, body: object = { message: 'Refused.' }): Answer {
    return { status, body }
}

/** Answers by method and path below the API's address; a route keeps its answer until it gets another one. */
export class FakeServer {
    readonly asked: Asked[] = []
    private readonly answers = new Map<string, Answer>()
    private readonly held = new Map<string, Promise<Answer | undefined>[]>()

    constructor() {
        this.on('GET reports', data(ROWS))
        for (const report of [REPORTS.conversation, REPORTS.waiting, REPORTS.reopened, REPORTS.asking, REPORTS.confirmed, REPORTS.declined, REPORTS.closed]) {
            this.on(`GET reports/${report.id}`, data(report))
        }
        vi.stubGlobal('fetch', (address: string, init: RequestInit) => this.fetch(address, init))
    }

    on(route: string, answer: Answer): void {
        this.answers.set(route, answer)
    }

    /** The next request to this route waits until the function it gives is called, with an answer or for the usual one. */
    hold(route: string): (answer?: Answer) => Promise<void> {
        let release: (answer?: Answer) => void = () => undefined
        const waiting = new Promise<Answer | undefined>((resolve) => {
            release = resolve
        })
        this.held.set(route, [...(this.held.get(route) ?? []), waiting])

        return async (answer) => {
            release(answer)
            await settle()
        }
    }

    routes(): string[] {
        return this.asked.map(({ route }) => route)
    }

    count(route: string): number {
        return this.routes().filter((asked) => asked === route).length
    }

    private async fetch(address: string, init: RequestInit): Promise<Response> {
        const url = new URL(address)
        const route = `${init.method ?? 'GET'} ${url.pathname.replace(API, '')}`
        this.asked.push({ route, url, headers: init.headers as Record<string, string>, body: typeof init.body === 'string' ? JSON.parse(init.body) : null })
        const answer = (await this.held.get(route)?.shift()) ?? this.answers.get(route) ?? refusal(404)
        if (answer === 'lost') throw new TypeError('Failed to fetch')

        return new Response(JSON.stringify(answer.body), { status: answer.status, headers: { Date: 'Mon, 15 Jun 2026 12:00:00 GMT' } })
    }
}

/** jsdom cannot scroll. The newest browsers answer with a promise. */
export function fakeScrolling(): void {
    Element.prototype.scrollIntoView = vi.fn(() => Promise.resolve())
}

/** Browsers take the focus from a button that gets disabled; jsdom does not. */
export function loseFocus(): void {
    act(() => (document.activeElement as HTMLElement).blur())
}

/** Lets every answer that is there arrive. */
export async function settle(): Promise<void> {
    await act(async () => {
        for (let turn = 0; turn < 5; turn++) await new Promise((resolve) => setTimeout(resolve))
    })
}

interface Drawing {
    config?: Partial<ReportsScreenConfig>
    standalone?: boolean
    heading?: boolean
    strict?: boolean
}

/** Draws the screen as an element does, and waits for what it loads at once. */
export async function drawReports({ config, standalone, heading, strict = false }: Drawing = {}): Promise<UserEvent> {
    const reports = (
        <SurfaceContext.Provider value={{ overlay: document.body }}>
            <MyReports config={reportsScreenConfig(config)} standalone={standalone} heading={heading} />
        </SurfaceContext.Provider>
    )
    const user = userEvent.setup()
    render(strict ? <StrictMode>{reports}</StrictMode> : reports)
    await settle()

    return user
}

export const rowNames = () => Array.from(document.querySelectorAll('.fb-row__title')).map((title) => title.textContent)
export const row = (title: RegExp | string) => screen.getByRole('button', { name: typeof title === 'string' ? new RegExp(title) : title })
