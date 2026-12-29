import { useCallback, useEffect, useRef, useState } from 'react'
import { loadBoard, moveCard, openBoardReport, postComment, ReportApiError, reportInAddress, sendComment, setInAddress, setStatus } from '../../core'
import type { BoardCard, BoardDocument, CardPlace, DeveloperReport, Label, OutgoingFile, Status, Written } from '../../core'
import { useScreen } from '../ScreenRoot'
import { useLoad } from '../useLoad'
import type { Loaded } from '../useLoad'
import { reason } from './labels'
import { takeTurns } from './turns'

export interface Note {
    written: Written
    internal: boolean
}

export interface Reports {
    board: Loaded<BoardDocument>
    /** The report of the dialog, in the address too; null when there is none. */
    openId: number | null
    report: Loaded<DeveloperReport>
    open: (id: number) => void
    close: () => void
    /** Why a change of a report was not made, when the dialog it was made in is closed; gone with the next action. */
    problem: { id: number; text: string } | null
    /** Takes the problem away, or only one of this report. */
    dismiss: (id?: number) => void
    move: (id: number, status: Status, shown: Status, place: CardPlace) => void
    /** Runs a change of the open report. The rest of these do too, and reject like it. */
    save: (write: () => Promise<DeveloperReport>, guess?: (report: DeveloperReport) => DeveloperReport) => Promise<void>
    changeStatus: (status: Status, shown: Status) => Promise<void>
    /** Runs a change of the board's labels, which any report can carry. */
    saveLabels: (write: () => Promise<readonly Label[]>) => Promise<void>
    /** Gives whether every image was saved. */
    comment: (note: Note, files: readonly OutgoingFile[], onProgress: (percent: number) => void) => Promise<boolean>
    /** Reads a report again after one of its texts was edited. */
    reread: (id: number) => Promise<void>
    /** What went wrong with a report whose dialog was closed meanwhile. */
    tell: (id: number, text: string) => void
}

/** What a card shows of a report, from the report's own document. */
function cardOf(report: DeveloperReport, card: BoardCard): BoardCard {
    const { type, title, status, priority, reporter, assignee, cover, answer, attachments, feed, prepared, labels, due_on, members, checklists } = report
    const comments = feed.filter((entry) => entry.kind === 'comment')
    const internal = comments.filter((comment) => comment.internal).length
    const tasks = checklists.flatMap((list) => list.tasks)

    return {
        ...card,
        ...{ type, title, status, priority, reporter, assignee, cover, answer, internal, labels, due_on },
        replies: comments.length - internal,
        attachments: attachments.length,
        news: card.news && { new: false, unread: 0 },
        prepared: prepared !== null,
        members: members.map(({ name }) => name),
        tasks: tasks.length === 0 ? null : { done: tasks.filter((task) => task.done).length, total: tasks.length },
    }
}

/** The cards as the server will send them: below the one above, else above the one below, else where the card was. */
function moved(cards: readonly BoardCard[], id: number, status: Status, { above, below }: CardPlace): readonly BoardCard[] {
    const others = cards.filter((card) => card.id !== id)
    const at = (neighbour: number | null) => others.findIndex((card) => card.id === neighbour && card.status === status)
    const index = at(above) === -1 ? at(below) : at(above) + 1
    if (index === -1) return cards.map((card) => (card.id === id ? { ...card, status } : card))

    return [...others.slice(0, index), ...cards.filter((card) => card.id === id).map((card) => ({ ...card, status })), ...others.slice(index)]
}

/** The numbers count the reports that are resolved or closed. */
function isCounted(status: Status): boolean {
    return status === 'resolved' || status === 'closed'
}

/** The board and the report that is open on it, and every request that changes one of them. */
export function useReports(): Reports {
    const screen = useScreen()
    const { api, t } = screen
    const [turns] = useState(takeTurns)
    const board = useLoad('board', () => turns.take(() => loadBoard(api)))
    const { set: setBoard, change: changeBoard, reload: reloadBoard } = board
    const cards = useRef<readonly BoardCard[]>([])
    useEffect(() => {
        cards.current = board.data?.reports ?? []
    })

    useEffect(() => {
        document.addEventListener('feedback-board:sent', reloadBoard)

        return () => document.removeEventListener('feedback-board:sent', reloadBoard)
    }, [reloadBoard])

    const [openId, setOpenId] = useState(reportInAddress)
    // The same, for requests that waited or took a while. Opening a report again makes another one.
    const opening = useRef({ id: openId })
    const [problem, setProblem] = useState<Reports['problem']>(null)
    const dismiss = useCallback((id?: number) => setProblem((now) => (id === undefined || now?.id === id ? null : now)), [])
    const underway = useRef(new Map<number, { shown: Status }>())

    const open = useCallback((id: number) => {
        opening.current = { id }
        dismiss()
        setInAddress('report', id)
        setOpenId(id)
    }, [dismiss])

    function leave(): void {
        opening.current = { id: null }
        setInAddress('report', null)
        setOpenId(null)
    }

    /** Others work on the board too, so it is read again. */
    function close(): void {
        if (openId !== null) dismiss(openId)
        leave()
        reloadBoard()
    }

    /** The one place where the card follows the report. */
    function show(report: DeveloperReport): void {
        setBoard((now) => ({ ...now, reports: now.reports.map((card) => (card.id === report.id ? cardOf(report, card) : card)) }))
        const card = cards.current.find(({ id }) => id === report.id)
        if (card === undefined || (card.status === report.status && card.answer === report.answer)) return
        if (isCounted(card.status) || isCounted(report.status)) reloadBoard()
    }

    function ask(request: () => Promise<DeveloperReport>): Promise<DeveloperReport> {
        return turns.take(async () => {
            try {
                const report = await request()
                show(report)

                return report
            } catch (error) {
                if (error instanceof ReportApiError && error.data !== null) show(error.data as DeveloperReport)
                throw error
            }
        })
    }

    const report = useLoad(board.data === null ? null : openId, () =>
        ask(async () => {
            // Reading marks a report as read, so one that was closed before its turn is not asked for.
            if (openId === null || opening.current.id !== openId) throw new Error('closed')

            return openBoardReport(api, openId).catch((error: unknown) => {
                if (error instanceof ReportApiError && error.status === 404) {
                    if (opening.current.id === openId) leave()
                    if (cards.current.some(({ id }) => id === openId)) reloadBoard()
                }
                throw error
            })
        }),
    )
    const { set: setReport, change: changeReport, reload: reloadReport } = report

    function tell(id: number, error: unknown): void {
        setProblem({ id, text: reason(screen, error, id) })
    }

    /** The dialog says what went wrong with its changes. When it was closed meanwhile, the board does, or the next dialog of the report. */
    async function heard<T>(id: number, work: Promise<T>): Promise<T> {
        const mine = opening.current
        try {
            return await work
        } catch (error) {
            if (opening.current !== mine) tell(id, error)
            throw error
        }
    }

    /**
     * Sends the status that was on the screen, so that a "Not yet" the developer has not seen is not overruled.
     * While an earlier change is on its way, the screen shows a guess, and "resolved" stays what was seen.
     */
    async function withShown<T>(id: number, shown: Status, write: (shown: Status) => Promise<T>): Promise<T> {
        const mine = { shown: underway.current.get(id)?.shown === 'resolved' ? 'resolved' : shown } as const
        underway.current.set(id, mine)
        try {
            return await write(mine.shown)
        } finally {
            if (underway.current.get(id) === mine) underway.current.delete(id)
        }
    }

    async function move(id: number, status: Status, picked: Status, place: CardPlace): Promise<void> {
        const card = cards.current.find((one) => one.id === id)
        if (card === undefined || (card.status === status && place.above === null && place.below === null)) return

        const behind = opening.current.id === id
        const guess = (now: BoardDocument) => ({ ...now, reports: moved(now.reports, id, status, place) })
        // With a place, the server takes the same status twice for a card that only changes its place.
        const change = (shown: Status) => ({ report: id, status, shown, ...(shown === status && picked !== status ? {} : place) })
        dismiss()
        try {
            await withShown(id, picked, (shown) => changeBoard(() => turns.take(() => moveCard(api, change(shown))), guess))
            dismiss(id)
        } catch (error) {
            tell(id, error)
        }
        if (behind && opening.current.id === id) reloadReport()
    }

    async function save(write: () => Promise<DeveloperReport>, guess?: (report: DeveloperReport) => DeveloperReport): Promise<void> {
        const id = openId as number
        // Something in steps goes on after its dialog was closed, and another report may be open by then.
        if (opening.current.id !== id) {
            await ask(write).catch((error: unknown) => {
                tell(id, error)
                throw error
            })

            return
        }
        await heard(id, changeReport(() => ask(write), guess))
    }

    function changeStatus(status: Status, picked: Status): Promise<void> {
        const id = openId as number

        return withShown(id, picked, (shown) =>
            save(
                () => setStatus(api, id, { status, shown }),
                (now) => ({ ...now, status }),
            ),
        )
    }

    async function saveLabels(write: () => Promise<readonly Label[]>): Promise<void> {
        const show = (labels: readonly Label[]) => setBoard((now) => ({ ...now, labels }))
        const request = turns.take(async () => {
            try {
                show(await write())
            } catch (error) {
                if (error instanceof ReportApiError && error.data !== null) show(error.data as readonly Label[])
                throw error
            }
        })
        await heard(openId as number, request)
    }

    async function comment({ written: { text: body, format }, internal }: Note, files: readonly OutgoingFile[], onProgress: (percent: number) => void): Promise<boolean> {
        const id = openId as number
        const mine = opening.current
        const send = () => sendComment(api, files, (first, progress) => postComment(api, id, { body, format, internal, file: first?.file ?? null, key: first?.key }, progress), onProgress)
        if (files.length === 0) {
            await save(async () => (await send()).posted.report)

            return true
        }

        // Images can take minutes and nothing waits for them, so the answer may be older than what is shown by then.
        const alone = turns.watch()
        const { posted, failed } = await heard(id, send())
        const shown = opening.current.id === id
        if (files.length === 1 && alone()) {
            show(posted.report)
            if (shown) setReport(posted.report)
        } else if (shown) {
            reloadReport()
        } else {
            reloadBoard()
        }
        if (failed.length > 0 && opening.current !== mine) setProblem({ id, text: t('composer.images_failed') })

        return failed.length === 0
    }

    async function reread(id: number): Promise<void> {
        if (opening.current.id === id) await changeReport(() => ask(() => openBoardReport(api, id))).catch(reloadReport)
        else reloadBoard()
    }

    return {
        ...{ board, openId, report, open, close, problem, dismiss, save, changeStatus, saveLabels, comment, reread },
        tell: (id, text) => opening.current.id !== id && setProblem({ id, text }),
        move: (id, status, shown, place) => void move(id, status, shown, place),
    }
}
