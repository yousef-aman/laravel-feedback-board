import { act, createEvent, fireEvent, render, screen, within } from '@testing-library/react'
import type { RenderResult } from '@testing-library/react'
import { StrictMode } from 'react'
import { vi } from 'vitest'
import type { BoardCard, BoardDocument, BoardScreenConfig, DeveloperReport, Status, StringTree } from '../../../../ui/core/contract'
import { Board } from '../../../../ui/react/board/Board'
import { SurfaceContext } from '../../../../ui/react/Surface'
import agentKeys from '../../../contract/agent-keys.json'
import agentKeysIssued from '../../../contract/agent-keys-issued.json'
import agentKeysRevoked from '../../../contract/agent-keys-revoked.json'
import board from '../../../contract/board.json'
import labelChanged from '../../../contract/board-label-changed.json'
import labelCreated from '../../../contract/board-label-created.json'
import labelRefused from '../../../contract/board-label-refused.json'
import boardMoved from '../../../contract/board-moved.json'
import boardRefusedMove from '../../../contract/board-refused-move.json'
import anonymous from '../../../contract/board-report-anonymous.json'
import approved from '../../../contract/board-report-approved.json'
import asking from '../../../contract/board-report-asking.json'
import assignee from '../../../contract/board-report-assignee.json'
import checklist from '../../../contract/board-report-checklist.json'
import comment from '../../../contract/board-report-comment.json'
import confirmed from '../../../contract/board-report-confirmed.json'
import conversation from '../../../contract/board-report-conversation.json'
import discarded from '../../../contract/board-report-discarded.json'
import due from '../../../contract/board-report-due.json'
import edited from '../../../contract/board-report-edited.json'
import label from '../../../contract/board-report-label.json'
import member from '../../../contract/board-report-member.json'
import priority from '../../../contract/board-report-priority.json'
import refusedLabel from '../../../contract/board-report-refused-label.json'
import refusedReply from '../../../contract/board-report-refused-reply.json'
import refusedStatus from '../../../contract/board-report-refused-status.json'
import reopened from '../../../contract/board-report-reopened.json'
import sent from '../../../contract/board-report-sent.json'
import status from '../../../contract/board-report-status.json'
import suggestion from '../../../contract/board-report-suggestion.json'
import task from '../../../contract/board-report-task.json'
import taskDone from '../../../contract/board-report-task-done.json'
import taskMoved from '../../../contract/board-report-task-moved.json'
import waiting from '../../../contract/board-report-waiting.json'
import boardScreen from '../../../contract/board-screen.json'
import boardTeam from '../../../contract/board-team.json'
import commentAttachment from '../../../contract/comment-attachment.json'
import { FakeUpload } from '../../core/fakes'

export const recorded = {
    agentKeys,
    agentKeysIssued,
    agentKeysRevoked,
    anonymous,
    approved,
    asking,
    assignee,
    board,
    boardMoved,
    boardRefusedMove,
    boardTeam,
    checklist,
    comment,
    commentAttachment,
    confirmed,
    conversation,
    discarded,
    due,
    edited,
    label,
    labelChanged,
    labelCreated,
    labelRefused,
    member,
    priority,
    refusedLabel,
    refusedReply,
    refusedStatus,
    reopened,
    sent,
    status,
    suggestion,
    task,
    taskDone,
    taskMoved,
    waiting,
}

export interface Answer {
    status: number
    body: unknown
}

export const ok = (body: unknown): Answer => ({ status: 200, body })
export const boardWith = (change: (card: BoardCard) => Partial<BoardCard>, numbers: Partial<BoardDocument['numbers']> = {}): Answer => {
    const { data } = board as unknown as { data: BoardDocument }

    return ok({ data: { ...data, reports: data.reports.map((card) => ({ ...card, ...change(card) })), numbers: { ...data.numbers, ...numbers } } })
}
export const reportWith = (of: { data: unknown }, change: Partial<DeveloperReport>): Answer => ok({ data: { ...(of.data as DeveloperReport), ...change } })

/** Answers by address and keeps what was asked. An answer can be held back, and given in any order. */
export class Server {
    /** `GET board`, `POST board/moves {"report":10,"status":"in_review","shown":"new"}`, in the order they came. */
    readonly asked: string[] = []
    readonly addresses: string[] = []
    readonly #answers = new Map<string, (Answer | 'lost')[]>()
    readonly #held = new Map<string, ((answer: Answer | 'lost' | undefined) => void)[]>()

    constructor() {
        FakeUpload.install()
        vi.stubGlobal('fetch', (url: string, init: RequestInit) => this.#answer(url, init))
        this.on('GET board', ok(board))
        const reports = { 1: null, 2: null, 3: confirmed, 4: reopened, 5: conversation, 6: null, 7: suggestion, 8: asking, 9: anonymous, 10: waiting }
        for (const [id, report] of Object.entries(reports)) if (report !== null) this.on(`GET board/reports/${id}`, ok(report))
        this.on('GET agent-keys', ok(agentKeys)).on('GET board/team', ok(boardTeam))
    }

    /** One answer after the other; the last one stays. */
    on(request: string, ...answers: (Answer | 'lost')[]): this {
        this.#answers.set(request, answers)

        return this
    }

    /** The next requests to this address wait for `give`. */
    hold(request: string): this {
        this.#held.set(request, [])

        return this
    }

    /** Gives the oldest waiting request its answer, by default the one it would have got. */
    async give(request: string, answer?: Answer | 'lost'): Promise<void> {
        const next = this.#held.get(request)?.shift()
        if (next === undefined) throw new Error(`Nobody waits for ${request}. Asked so far: ${this.asked.join(', ')}`)
        await act(async () => {
            next(answer)
            await ticks()
        })
    }

    async #answer(url: string, init: RequestInit): Promise<Response> {
        const address = new URL(url)
        const request = `${init.method ?? 'GET'} ${address.pathname.replace('/feedback-board/api/v1/', '')}`
        this.addresses.push(url)
        this.asked.push(typeof init.body === 'string' ? `${request} ${init.body}` : request)

        const answers = this.#answers.get(request) ?? []
        const usual = answers.length > 1 ? answers.shift() : answers[0]
        const waiting = this.#held.get(request)
        const given = waiting === undefined ? undefined : await new Promise<Answer | 'lost' | undefined>((resolve) => waiting.push(resolve))
        const answer = given ?? usual
        if (answer === undefined) throw new Error(`No answer for ${request}`)
        if (answer === 'lost') throw new TypeError('Failed to fetch')

        return new Response(JSON.stringify(answer.body), { status: answer.status, headers: { Date: 'Mon, 15 Jun 2026 12:00:00 GMT' } })
    }
}

async function ticks(): Promise<void> {
    for (let tick = 0; tick < 3; tick++) await new Promise((resolve) => setTimeout(resolve))
}

/** Lets every answer that is on its way arrive. */
export const settle = (): Promise<void> => act(ticks)

export function boardConfig(overrides: Partial<BoardScreenConfig> = {}): BoardScreenConfig {
    return { ...(boardScreen as unknown as BoardScreenConfig), editor: null, ...overrides }
}

function withText(tree: StringTree, [name = '', ...rest]: string[], text: string): StringTree {
    return { ...tree, [name]: rest.length === 0 ? text : withText(tree[name] as StringTree, rest, text) }
}

/** The screen of a person who reads Arabic, with these of its texts. */
export function arabicConfig(texts: Readonly<Record<string, string>>): BoardScreenConfig {
    const strings = Object.entries(texts).reduce((tree, [key, text]) => withText(tree, key.split('.'), text), boardConfig().strings)

    return boardConfig({ dir: 'rtl', locale: 'ar', strings })
}

export function visit(address: string): void {
    window.history.replaceState({ page: 'kept' }, '', address)
}

/** Draws the board as an element does, and waits for what it asks for. */
export async function draw(config = boardConfig(), { strict = false, standalone = false } = {}): Promise<RenderResult> {
    const element = (
        <SurfaceContext.Provider value={{ overlay: document.body }}>
            <Board config={config} standalone={standalone} />
        </SurfaceContext.Provider>
    )
    const drawn = render(strict ? <StrictMode>{element}</StrictMode> : element)
    await settle()

    return drawn
}

export function column(status: Status): HTMLElement {
    return document.querySelector<HTMLElement>(`.fb-col[data-status="${status}"]`) as HTMLElement
}

export function card(id: number): HTMLElement {
    const ref = Array.from(document.querySelectorAll('.fb-card__ref')).find((element) => element.textContent === `#${id}`)

    return ref?.closest<HTMLElement>('.fb-card') as HTMLElement
}

/** The numbers of the reports in each column that has some, from top to bottom. */
export function columns(): Partial<Record<Status, number[]>> {
    const found: Partial<Record<Status, number[]>> = {}
    for (const element of document.querySelectorAll<HTMLElement>('.fb-col')) {
        const ids = Array.from(element.querySelectorAll('.fb-card__ref')).map((ref) => Number(ref.textContent?.slice(1)))
        if (ids.length > 0) found[element.dataset['status'] as Status] = ids
    }

    return found
}

export const alerts = (): (string | null)[] => screen.queryAllByRole('alert').map((element) => element.textContent)

interface Point {
    x?: number
    y?: number
}

/** What a browser carries during a drag: it can be read only where it starts and where it is dropped. */
export function dragData(start: Readonly<Record<string, string>> = {}) {
    const values = new Map(Object.entries(start))
    let readable = true

    return {
        effectAllowed: 'uninitialized',
        files: [],
        get types() {
            return [...values.keys()]
        },
        setData: (type: string, value: string) => void values.set(type, value),
        getData: (type: string) => (readable ? (values.get(type) ?? '') : ''),
        protect: (on: boolean) => {
            readable = !on
        },
    }
}

/** Picks something up, a card unless `data` says otherwise. */
export function pickUp(from: HTMLElement | null, data = dragData()) {
    if (from !== null) fireEvent.dragStart(from, { dataTransfer: data })
    data.protect(true)

    /** The browser of the tests knows no place of the pointer. Without one it is above every card. */
    function send(name: 'dragEnter' | 'dragOver' | 'dragLeave' | 'drop', element: HTMLElement, { x = 0, y = -1 } = {}): boolean {
        const event = createEvent[name](element, { dataTransfer: data })
        Object.defineProperties(event, { clientX: { value: x }, clientY: { value: y } })

        return !fireEvent(element, event)
    }

    return {
        data,
        /** This and `over` say whether the element lets it be dropped. */
        enter: (element: HTMLElement, point?: Point) => send('dragEnter', element, point),
        leave: (element: HTMLElement, point?: Point) => send('dragLeave', element, point),
        over: (element: HTMLElement, point?: Point) => send('dragOver', element, point),
        drop(element: HTMLElement, point?: Point) {
            data.protect(false)
            const handled = send('drop', element, point)
            if (from?.isConnected) fireEvent.dragEnd(from, { dataTransfer: data })

            return handled
        },
        cancel: () => from !== null && fireEvent.dragEnd(from, { dataTransfer: data }),
    }
}

/** To the top of the column, or to the given height of it. */
export async function drag(id: number, to: Status, y?: number): Promise<void> {
    pickUp(card(id)).drop(column(to), y === undefined ? undefined : { y })
    await settle()
}

/** Gives every column a width of 100, and everything in a column a height of 100. */
export function layOut(): void {
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (this: HTMLElement) {
        if (this.classList.contains('fb-kanban__columns')) return new DOMRect(0, 0, 600, 1000)
        const column = this.closest('.fb-col')
        const left = 100 * Array.from(document.querySelectorAll('.fb-col')).findIndex((one) => one === column)
        if (this === column) return new DOMRect(left, 0, 100, 500)
        const shown = Array.from(this.parentElement?.children ?? []).filter((one) => !one.classList.contains('fb-card--away'))

        return new DOMRect(left, 100 * shown.indexOf(this), 100, 100)
    })
}

export async function open(id: number): Promise<HTMLElement> {
    fireEvent.click(card(id))
    await settle()

    return screen.getByRole('dialog')
}

export const button = (name: string, within_: HTMLElement = document.body): HTMLButtonElement => within(within_).getByRole<HTMLButtonElement>('button', { name })
