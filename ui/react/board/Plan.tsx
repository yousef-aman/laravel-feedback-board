import { useCallback, useEffect, useId, useRef, useState } from 'react'
import type { ReactNode } from 'react'
import { changeLabel, createLabel, deleteLabel, loadTeam, setDueDate, setLabel, setMember } from '../../core'
import type { BoardScreenConfig, DeveloperReport, Label, LabelColor, Person } from '../../core'
import { Icon } from '../Icon'
import { Avatar } from '../parts/Avatar'
import { LoadFailed } from '../parts/LoadFailed'
import { useScreen } from '../ScreenRoot'
import { focusInto } from '../useDialog'
import { useFocusOnReturn } from '../useFocusBack'
import { useLoad } from '../useLoad'
import { Due, isOverdue } from './Card'
import { InlineForm, useEscape } from './InlineForm'
import { LABEL_COLORS, Tag } from './labels'
import type { Reports } from './useReports'

export interface PlanProps {
    report: DeveloperReport
    reports: Reports
    /** Runs a change and says whether it was made. What went wrong stands above the report. */
    change: (run: () => Promise<void>) => Promise<boolean>
}

type Part = 'due' | 'members' | 'labels'

/** Opens below the properties and takes the focus. */
function Panel({ id, labelledBy, onClose, children }: { id: string; labelledBy: string; onClose: () => void; children: ReactNode }) {
    const { t } = useScreen()
    const panel = useRef<HTMLDivElement>(null)
    useEscape(panel, onClose)
    useEffect(() => {
        if (panel.current !== null) focusInto(panel.current)
    }, [])

    return (
        <div ref={panel} id={id} className="fb-plan" role="group" aria-labelledby={labelledBy}>
            {children}
            <div className="fb-actions">
                <button type="button" className="fb-btn fb-btn--sm" onClick={onClose}>
                    {t('close')}
                </button>
            </div>
        </div>
    )
}

function DueForm({ report: { id, due_on }, reports, change, onClose }: PlanProps & { onClose: () => void }) {
    const { api, t } = useScreen()
    const input = useRef<HTMLInputElement>(null)
    useEffect(() => input.current?.focus(), [])

    async function save(day: string | null): Promise<void> {
        const saved = await change(() =>
            reports.save(
                () => setDueDate(api, id, day),
                (now) => ({ ...now, due_on: day }),
            ),
        )
        if (saved) onClose()
    }

    return (
        <InlineForm
            onSubmit={() => save(input.current?.value || null)}
            onCancel={onClose}
            more={
                due_on !== null && (
                    <button type="button" className="fb-btn fb-btn--sm" onClick={() => void save(null)}>
                        {t('plan.remove_date')}
                    </button>
                )
            }
        >
            <input ref={input} type="date" className="fb-input" aria-label={t('plan.due')} defaultValue={due_on ?? ''} min="2000-01-01" required />
        </InlineForm>
    )
}

function Members({ report: { id, members }, reports, change }: PlanProps) {
    const { api, t } = useScreen()
    const { data: team, error, reload } = useLoad('team', () => loadTeam(api))
    const list = useRef<HTMLUListElement>(null)
    const loaded = team !== null
    useEffect(() => {
        // The panel gave the focus to its first control, which is "Close" while the people are on their way.
        const { current } = list
        const { activeElement } = (current?.getRootNode() ?? document) as Document | ShadowRoot
        if (current !== null && current.parentElement?.contains(activeElement) === true) focusInto(current)
    }, [loaded])
    if (team === null) return error === null ? null : <LoadFailed error={error} onRetry={reload} />

    const isOn = ({ key }: Person) => members.some((member) => member.key === key)
    // Somebody who left the team can still be on the report.
    const people = [...members.filter(({ key }) => !team.some((person) => person.key === key)), ...team]

    function put(person: Person, on: boolean): void {
        void change(() =>
            reports.save(
                () => setMember(api, id, person.key, on),
                (now) => ({ ...now, members: [...now.members.filter(({ key }) => key !== person.key), ...(on ? [person] : [])] }),
            ),
        )
    }

    return (
        <>
            <ul ref={list} className="fb-choices">
                {people.map((person) => (
                    <li key={person.key} className="fb-choice">
                        <label className="fb-check">
                            <input type="checkbox" checked={isOn(person)} onChange={(event) => put(person, event.currentTarget.checked)} />
                            <Avatar name={person.name} />
                            <bdi>{person.name}</bdi>
                        </label>
                    </li>
                ))}
            </ul>
            {team.length < 2 && <p className="fb-hint">{t('plan.only_you')}</p>}
        </>
    )
}

interface LabelFormProps {
    /** The one it changes; without one it makes a new one. */
    label?: Label
    onSave: (label: Omit<Label, 'id'>) => Promise<void>
    onCancel: () => void
    onDelete?: () => void
}

function LabelForm({ label, onSave, onCancel, onDelete }: LabelFormProps) {
    const { t } = useScreen()
    const uid = useId()
    const [name, setName] = useState(label?.name ?? '')
    const [color, setColor] = useState<LabelColor>(label?.color ?? 'blue')
    const input = useRef<HTMLInputElement>(null)
    useEffect(() => input.current?.focus(), [])

    return (
        <InlineForm
            onSubmit={() => onSave({ name, color })}
            onCancel={onCancel}
            more={
                onDelete && (
                    <button type="button" className="fb-btn fb-btn--sm fb-btn--danger" onClick={onDelete}>
                        {t('plan.delete')}
                    </button>
                )
            }
        >
            <input
                ref={input}
                className="fb-input"
                aria-label={t('plan.name')}
                placeholder={t('plan.name')}
                value={name}
                onChange={(event) => setName(event.currentTarget.value)}
                required
                maxLength={50}
                dir="auto"
                autoComplete="off"
            />
            <fieldset className="fb-fieldset fb-swatches">
                <legend className="fb-sr-only">{t('plan.color')}</legend>
                {LABEL_COLORS.map((one) => (
                    <label key={one} className="fb-swatch" title={t(`plan.colors.${one}`)}>
                        <input type="radio" className="fb-swatch__input" name={`${uid}-color`} value={one} checked={one === color} onChange={() => setColor(one)} />
                        <span className={`fb-swatch__dot fb-tag--${one}`} aria-hidden="true" />
                        <span className="fb-sr-only">{t(`plan.colors.${one}`)}</span>
                    </label>
                ))}
            </fieldset>
        </InlineForm>
    )
}

interface LabelRowProps extends PlanProps {
    label: Label
    editing: boolean
    onEdit: (on: boolean) => void
    onDeleted: () => void
}

function LabelRow({ label, report, reports, change, editing, onEdit, onDeleted }: LabelRowProps) {
    const { api, t } = useScreen()
    const uid = useId()
    const button = useFocusOnReturn()

    function put(on: boolean): void {
        void change(() =>
            reports.save(
                () => setLabel(api, report.id, label.id, on),
                (now) => ({ ...now, labels: [...now.labels.filter((id) => id !== label.id), ...(on ? [label.id] : [])] }),
            ),
        )
    }

    async function save(next: Omit<Label, 'id'>): Promise<void> {
        if (await change(() => reports.saveLabels(() => changeLabel(api, label.id, next)))) onEdit(false)
    }

    async function remove(): Promise<void> {
        if (!window.confirm(t('plan.delete_label'))) return
        if (await change(() => reports.saveLabels(() => deleteLabel(api, label.id)))) onDeleted()
    }

    return editing ? (
        <li>
            <LabelForm label={label} onSave={save} onCancel={() => onEdit(false)} onDelete={() => void remove()} />
        </li>
    ) : (
        <li className="fb-choice">
            <label className="fb-check" id={uid}>
                <input type="checkbox" checked={report.labels.includes(label.id)} onChange={(event) => put(event.currentTarget.checked)} />
                <Tag label={label} />
            </label>
            <button ref={button} type="button" className="fb-pencil" aria-describedby={uid} onClick={() => onEdit(true)}>
                <Icon name="pencil" />
                <span className="fb-sr-only">{t('outcomes.edit')}</span>
            </button>
        </li>
    )
}

function Labels({ report, reports, change }: PlanProps) {
    const { api, t } = useScreen()
    const labels = reports.board.data?.labels ?? []
    const [editing, setEditing] = useState<number | 'new' | null>(labels.length === 0 ? 'new' : null)
    const button = useFocusOnReturn(editing === 'new')
    const [deleted, setDeleted] = useState(0)

    /** Whoever makes a label wants it on the report that is open. */
    async function create(label: Omit<Label, 'id'>): Promise<void> {
        await change(async () => {
            let id = 0
            await reports.saveLabels(async () => {
                const created = await createLabel(api, label)
                id = created.id

                return created.labels
            })
            setEditing(null)
            await reports.save(() => setLabel(api, report.id, id, true))
        })
    }

    return (
        <>
            {labels.length > 0 && (
                <ul className="fb-choices">
                    {labels.map((label) => (
                        <LabelRow
                            key={label.id}
                            label={label}
                            editing={editing === label.id}
                            onEdit={(on) => setEditing(on ? label.id : null)}
                            onDeleted={() => {
                                setEditing(null)
                                setDeleted((count) => count + 1)
                            }}
                            {...{ report, reports, change }}
                        />
                    ))}
                </ul>
            )}
            {editing === 'new' ? (
                <LabelForm onSave={create} onCancel={() => setEditing(null)} />
            ) : (
                <div>
                    {/* Another one after a deletion, so that it takes the focus the label had. */}
                    <button key={deleted} ref={button} type="button" className="fb-btn fb-btn--sm" onClick={() => setEditing('new')}>
                        <Icon name="plus" />
                        {t('plan.new_label')}
                    </button>
                </div>
            )}
        </>
    )
}

/** When the work is due, who else is on it, and its labels. Each opens in place to be changed. */
export function Plan(props: PlanProps) {
    const { t } = useScreen<BoardScreenConfig>()
    const uid = useId()
    const { report, reports } = props
    const { due_on, members } = report
    const labels = (reports.board.data?.labels ?? []).filter(({ id }) => report.labels.includes(id))
    const [open, setOpen] = useState<Part | null>(null)
    const buttons = useRef<Partial<Record<Part, HTMLButtonElement | null>>>({})
    const close = useCallback(() => {
        if (open !== null) buttons.current[open]?.focus({ preventScroll: true })
        setOpen(null)
    }, [open])

    const none = <span className="fb-muted">{t('plan.none')}</span>
    const parts: [Part, ReactNode][] = [
        ['due', due_on === null ? none : <Due on={due_on} late={isOverdue(report)} />],
        [
            'members',
            members.length === 0
                ? none
                : members.map(({ key, name }) => (
                      <span key={key} className="fb-member">
                          <Avatar name={name} />
                          <bdi>{name}</bdi>
                      </span>
                  )),
        ],
        ['labels', labels.length === 0 ? none : labels.map((label) => <Tag key={label.id} label={label} />)],
    ]

    return (
        <>
            {parts.map(([part, now]) => (
                <div key={part} className="fb-prop">
                    <span id={`${uid}-${part}`} className="fb-prop__label">
                        {t(`plan.${part}`)}
                    </span>
                    <div className="fb-prop__who">
                        {now}
                        <button
                            ref={(button) => {
                                buttons.current[part] = button
                            }}
                            id={`${uid}-${part}-edit`}
                            type="button"
                            className="fb-btn fb-btn--sm"
                            aria-labelledby={`${uid}-${part}-edit ${uid}-${part}`}
                            aria-expanded={open === part}
                            aria-controls={open === part ? `${uid}-panel` : undefined}
                            onClick={() => (open === part ? close() : setOpen(part))}
                        >
                            {t('outcomes.edit')}
                        </button>
                    </div>
                </div>
            ))}
            {open === 'due' && (
                <div id={`${uid}-panel`} className="fb-plan">
                    <DueForm {...props} onClose={close} />
                </div>
            )}
            {(open === 'members' || open === 'labels') && (
                <Panel key={open} id={`${uid}-panel`} labelledBy={`${uid}-${open}`} onClose={close}>
                    {open === 'members' ? <Members {...props} /> : <Labels {...props} />}
                </Panel>
            )}
        </>
    )
}
