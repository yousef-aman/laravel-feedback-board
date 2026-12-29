import { Fragment, useId, useLayoutEffect, useRef, useState } from 'react'
import type { DragEvent, FormEvent, KeyboardEvent } from 'react'
import { addChecklist, addTask, changeTask, deleteChecklist, deleteTask, moveTask, renameChecklist } from '../../core'
import type { Checklist, DeveloperReport, Task } from '../../core'
import { Icon } from '../Icon'
import { useScreen } from '../ScreenRoot'
import { isFocusFree, useFocusOnReturn } from '../useFocusBack'
import { TextForm } from './InlineForm'
import type { PlanProps } from './Plan'

const TITLE_MAX = 120
const TEXT_MAX = 500

/** Before which of the other tasks of a checklist. */
interface Spot {
    checklist: number
    index: number
}

function isTask({ dataTransfer }: DragEvent): boolean {
    return dataTransfer.types.includes('task')
}

/** None while its text is being changed: the arrows and the mouse belong to the field then. */
function taskAt(target: EventTarget): number | null {
    const row = (target as Element).closest<HTMLElement>('[data-task][draggable]')

    return row === null ? null : Number(row.dataset['task'])
}

function spotAt({ target, clientY }: DragEvent, id: number | null): Spot | null {
    const list = (target as Element).closest<HTMLElement>('[data-checklist]')
    if (list === null) return null
    const others = Array.from(list.querySelectorAll<HTMLElement>('[data-task]')).filter((row) => row.dataset['task'] !== String(id))
    const index = others.findIndex((row) => {
        const { top, height } = row.getBoundingClientRect()

        return clientY < top + height / 2
    })

    return { checklist: Number(list.dataset['checklist']), index: index === -1 ? others.length : index }
}

/** One step up or down, past the end of a checklist into the next one. */
function stepped(lists: readonly Checklist[], id: number, by: -1 | 1): Spot | null {
    const at = lists.findIndex(({ tasks }) => tasks.some((task) => task.id === id))
    const list = lists[at]
    if (list === undefined) return null
    const index = list.tasks.findIndex((task) => task.id === id) + by
    if (list.tasks[index] !== undefined) return { checklist: list.id, index }
    const next = lists[at + by]

    return next === undefined ? null : { checklist: next.id, index: by === 1 ? 0 : next.tasks.length }
}

function moved(lists: readonly Checklist[], id: number, { checklist, index }: Spot): readonly Checklist[] {
    const task = lists.flatMap(({ tasks }) => tasks).find((one) => one.id === id)
    if (task === undefined) return lists

    return lists.map((list) => {
        const others = list.tasks.filter((one) => one.id !== id)

        return { ...list, tasks: list.id === checklist ? [...others.slice(0, index), task, ...others.slice(index)] : others }
    })
}

function withTask(report: DeveloperReport, id: number, change: Partial<Task>): DeveloperReport {
    return {
        ...report,
        checklists: report.checklists.map((list) => ({ ...list, tasks: list.tasks.map((task) => (task.id === id ? { ...task, ...change } : task)) })),
    }
}

interface RowProps extends PlanProps {
    task: Task
    away: boolean
    onDelete: () => void
}

function TaskRow({ task: { id, text, done }, report, reports, change, away, onDelete }: RowProps) {
    const { api, t } = useScreen()
    const uid = useId()
    const [editing, setEditing] = useState(false)
    const button = useFocusOnReturn()

    function check(done: boolean): void {
        void change(() =>
            reports.save(
                () => changeTask(api, report.id, id, { done }),
                (now) => withTask(now, id, { done }),
            ),
        )
    }

    async function save(text: string): Promise<void> {
        if (await change(() => reports.save(() => changeTask(api, report.id, id, { text })))) setEditing(false)
    }

    if (editing) {
        return (
            <li className="fb-task fb-task--editing" data-task={id}>
                <TextForm label={t('plan.task')} text={text} max={TEXT_MAX} onSave={save} onCancel={() => setEditing(false)} onDelete={onDelete} />
            </li>
        )
    }

    return (
        <li className={away ? 'fb-task fb-task--away' : 'fb-task'} data-task={id} draggable>
            <button type="button" className="fb-task__grip" title={t('plan.move_task')} aria-describedby={uid} aria-keyshortcuts="Alt+ArrowUp Alt+ArrowDown">
                <Icon name="bars-2" />
                <span className="fb-sr-only">{t('plan.move_task')}</span>
            </button>
            <label className="fb-check" id={uid}>
                <input type="checkbox" checked={done} onChange={(event) => check(event.currentTarget.checked)} />
                <span className={done ? 'fb-task__done' : undefined} dir="auto">
                    {text}
                </span>
            </label>
            <button ref={button} type="button" className="fb-pencil" aria-describedby={uid} onClick={() => setEditing(true)}>
                <Icon name="pencil" />
                <span className="fb-sr-only">{t('outcomes.edit')}</span>
            </button>
        </li>
    )
}

function NewTask({ onAdd }: { onAdd: (text: string) => Promise<boolean> }) {
    const { t } = useScreen()
    const [text, setText] = useState('')
    const busy = useRef(false)

    /** The cursor stays, for the next one. */
    async function add(event: FormEvent): Promise<void> {
        event.preventDefault()
        if (busy.current || text.trim() === '') return
        busy.current = true
        if (await onAdd(text)) setText((now) => (now === text ? '' : now))
        busy.current = false
    }

    return (
        <form className="fb-task-new" onSubmit={(event) => void add(event)}>
            <input className="fb-input" aria-label={t('plan.task')} value={text} onChange={(event) => setText(event.currentTarget.value)} maxLength={TEXT_MAX} dir="auto" autoComplete="off" />
            <button type="submit" className="fb-btn fb-btn--sm">
                {t('plan.add_task')}
            </button>
        </form>
    )
}

interface HeadingProps extends PlanProps {
    list: Checklist
    titleId: string
    onDelete: () => void
}

function Heading({ list: { id, title, tasks }, titleId, report, reports, change, onDelete }: HeadingProps) {
    const { api, t } = useScreen()
    const [editing, setEditing] = useState(false)
    const button = useFocusOnReturn()
    const done = tasks.filter((task) => task.done).length

    async function save(title: string): Promise<void> {
        if (await change(() => reports.save(() => renameChecklist(api, report.id, id, title)))) setEditing(false)
    }

    function remove(): void {
        if (window.confirm(t('plan.delete_checklist'))) onDelete()
    }

    if (editing) return <TextForm label={t('plan.title')} text={title} max={TITLE_MAX} onSave={save} onCancel={() => setEditing(false)} onDelete={remove} />

    return (
        <>
            <div className="fb-section-head">
                <h3 id={titleId} className="fb-section-title">
                    <Icon name="check-circle" />
                    <bdi>{title}</bdi>
                </h3>
                {tasks.length > 0 && (
                    <span className="fb-muted">
                        <span aria-hidden="true" dir="ltr">
                            {done}/{tasks.length}
                        </span>
                        <span className="fb-sr-only">{t('plan.progress', { done, total: tasks.length })}</span>
                    </span>
                )}
                <button ref={button} type="button" className="fb-text-btn" aria-describedby={titleId} onClick={() => setEditing(true)}>
                    {t('outcomes.edit')}
                </button>
            </div>
            {tasks.length > 0 && <progress className="fb-progress" aria-hidden="true" value={done} max={tasks.length} />}
        </>
    )
}

/** What takes the focus next, once what is `gone` is gone: that had it. */
interface Focus {
    gone?: string
    next: string
}

/** What is left to do for a report. A task is put anywhere by dragging it, or by Alt and an arrow key. */
export function Checklists(props: PlanProps) {
    const { report, reports, change } = props
    const { api, t } = useScreen()
    const uid = useId()
    const lists = report.checklists
    const root = useRef<HTMLDivElement>(null)
    const [adding, setAdding] = useState(false)
    const button = useFocusOnReturn()
    const [dragged, setDragged] = useState<{ id: number; height: number } | null>(null)
    const [spot, setSpot] = useState<Spot | null>(null)
    const focus = useRef<Focus | null>(null)

    useLayoutEffect(() => {
        const { current } = root
        if (current === null || focus.current === null) return
        const { gone, next } = focus.current
        if (gone !== undefined && current.querySelector(gone) !== null) return
        focus.current = null
        if (gone === undefined || isFocusFree(current)) current.querySelector<HTMLElement>(next)?.focus()
    }, [lists])

    async function remove(gone: string, next: string, write: () => Promise<DeveloperReport>): Promise<void> {
        const mine = { gone, next }
        focus.current = mine
        if (!(await change(() => reports.save(write))) && focus.current === mine) focus.current = null
    }

    function removeTask(id: number, { id: list, tasks }: Checklist): void {
        const at = tasks.findIndex((task) => task.id === id)
        const beside = tasks[at + 1] ?? tasks[at - 1]
        const next = beside === undefined ? `[data-checklist="${list}"] .fb-text-btn` : `[data-task="${beside.id}"] :is(.fb-pencil, .fb-input)`
        void remove(`[data-task="${id}"]`, next, () => deleteTask(api, report.id, id))
    }

    function put(id: number, spot: Spot): void {
        const tasks = lists.find((list) => list.id === spot.checklist)?.tasks
        if (tasks === undefined || tasks[spot.index]?.id === id) return
        const others = tasks.filter((task) => task.id !== id)
        const place = { above: others[spot.index - 1]?.id ?? null, below: others[spot.index]?.id ?? null }
        void change(() =>
            reports.save(
                () => moveTask(api, report.id, id, { checklist: spot.checklist, ...place }),
                (now) => ({ ...now, checklists: moved(now.checklists, id, spot) }),
            ),
        )
    }

    function picked(event: DragEvent): void {
        const id = taskAt(event.target)
        if (id === null) return
        event.dataTransfer.effectAllowed = 'move'
        event.dataTransfer.setData('task', String(id))
        setDragged({ id, height: (event.target as HTMLElement).offsetHeight })
    }

    function over(event: DragEvent): void {
        if (!isTask(event)) return
        event.preventDefault()
        const next = spotAt(event, dragged?.id ?? null)
        if (next !== null) setSpot((now) => (now?.checklist === next.checklist && now.index === next.index ? now : next))
    }

    function left({ currentTarget, clientX, clientY }: DragEvent): void {
        const { left, right, top, bottom } = currentTarget.getBoundingClientRect()
        if (clientX < left || clientX > right || clientY < top || clientY > bottom) setSpot(null)
    }

    function ended(): void {
        setDragged(null)
        setSpot(null)
    }

    function dropped(event: DragEvent): void {
        if (!isTask(event)) return
        event.preventDefault()
        ended()
        const id = Number(event.dataTransfer.getData('task'))
        const at = spotAt(event, id)
        if (at !== null) put(id, at)
    }

    function pressed(event: KeyboardEvent): void {
        const id = taskAt(event.target)
        if (id === null || !event.altKey || (event.key !== 'ArrowUp' && event.key !== 'ArrowDown')) return
        event.preventDefault()
        const next = event.repeat ? null : stepped(lists, id, event.key === 'ArrowUp' ? -1 : 1)
        if (next === null) return
        // The browser drops the focus of an element that moves.
        focus.current = { next: `[data-task="${id}"] .fb-task__grip` }
        put(id, next)
    }

    async function create(title: string): Promise<void> {
        if (await change(() => reports.save(() => addChecklist(api, report.id, title)))) setAdding(false)
    }

    return (
        <div ref={root} className="fb-checklists" onDragStart={picked} onDragEnter={over} onDragOver={over} onDragLeave={left} onDrop={dropped} onDragEnd={ended} onKeyDown={pressed}>
            {lists.map((list) => {
                const others = list.tasks.filter((task) => task.id !== dragged?.id)
                const gap = spot?.checklist === list.id ? <li className="fb-task-gap" style={{ blockSize: dragged?.height }} /> : null
                const next = others[spot?.index ?? 0]

                return (
                    <section key={list.id} className="fb-section" data-checklist={list.id} aria-labelledby={`${uid}-${list.id}`}>
                        <Heading
                            list={list}
                            titleId={`${uid}-${list.id}`}
                            onDelete={() => void remove(`[data-checklist="${list.id}"]`, ':scope > div > .fb-btn', () => deleteChecklist(api, report.id, list.id))}
                            {...props}
                        />
                        <ul className="fb-tasks">
                            {list.tasks.map((task) => (
                                <Fragment key={task.id}>
                                    {task === next && gap}
                                    <TaskRow task={task} away={spot !== null && task.id === dragged?.id} onDelete={() => removeTask(task.id, list)} {...props} />
                                </Fragment>
                            ))}
                            {next === undefined && gap}
                        </ul>
                        <NewTask onAdd={(text) => change(() => reports.save(() => addTask(api, report.id, list.id, text)))} />
                    </section>
                )
            })}
            {adding ? (
                <TextForm label={t('plan.title')} text={t('plan.checklist')} max={TITLE_MAX} onSave={create} onCancel={() => setAdding(false)} />
            ) : (
                <div>
                    <button ref={button} type="button" className="fb-btn fb-btn--sm" onClick={() => setAdding(true)}>
                        <Icon name="check-circle" />
                        {t('plan.add_checklist')}
                    </button>
                </div>
            )}
        </div>
    )
}
