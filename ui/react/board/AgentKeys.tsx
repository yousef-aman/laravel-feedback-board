import { useEffect, useId, useRef, useState } from 'react'
import type { FormEvent } from 'react'
import { createAgentKey, listAgentKeys, ReportApiError, revokeAgentKey } from '../../core'
import type { AgentLevel, IconName, IssuedAgentKey } from '../../core'
import { Icon } from '../Icon'
import { Dialog } from '../parts/Drawer'
import { LoadFailed } from '../parts/LoadFailed'
import { RelativeTime } from '../parts/RelativeTime'
import { useScreen } from '../ScreenRoot'
import { useLoad } from '../useLoad'
import { CopyBlock } from './CopyBlock'
import { refusalOf } from './labels'
import { takeTurns } from './turns'

type Levels = readonly AgentLevel[]

const LEVEL_ICONS: Readonly<Record<AgentLevel, IconName>> = { notes: 'lock-closed', drafts: 'document', send: 'paper-airplane' }

/** Not in every environment. */
function intoView(element: HTMLElement | null): void {
    element?.scrollIntoView?.({ block: 'nearest' })
}

interface Problems {
    name?: string | undefined
    level?: string | undefined
    revoke?: string
}

function Problem({ text }: { text: string | undefined }) {
    return text === undefined ? null : (
        <span className="fb-error" role="alert">
            {text}
        </span>
    )
}

interface KeysProps {
    levels: Levels
    titleId: string
    /** Whether a key is being made. */
    creating: { current: boolean }
    onClose: () => void
}

/** One opening: what was typed and the new key are gone with it, and the key is kept nowhere else. */
function Keys({ levels, titleId, creating, onClose }: KeysProps) {
    const { api, t, ago, errorText } = useScreen()
    const uid = useId()
    const [turns] = useState(takeTurns)
    const keys = useLoad('keys', () => turns.take(() => listAgentKeys(api)))
    const [name, setName] = useState('')
    const [level, setLevel] = useState<AgentLevel>('notes')
    const [made, setMade] = useState<IssuedAgentKey | null>(null)
    const [problems, setProblems] = useState<Problems>({})
    const closeButton = useRef<HTMLButtonElement>(null)
    const revoked = useRef(false)
    const choice = levels.length > 1

    useEffect(() => {
        if (!revoked.current) return
        revoked.current = false
        // The pressed button is gone with its key.
        if (document.activeElement === document.body) closeButton.current?.focus({ preventScroll: true })
    }, [keys.data])

    function whyNot(error: unknown): Problems {
        const code = refusalOf(error)
        if (code === 'limit' || code === 'busy') return { name: t(`agents.${code}`) }
        const wrong = error instanceof ReportApiError ? error.errors : {}
        if (wrong['level'] !== undefined) return { name: wrong['name']?.[0], level: wrong['level'][0] }

        return { name: errorText(error, 'write') }
    }

    async function create(event: FormEvent<HTMLFormElement>): Promise<void> {
        event.preventDefault()
        if (creating.current) return
        creating.current = true
        setProblems({})
        try {
            const issued = await turns.take(() => createAgentKey(api, { name, level }))
            keys.set((now) => [issued.key, ...now])
            setMade(issued)
            setName('')
            setLevel('notes')
        } catch (error) {
            setProblems(whyNot(error))
        }
        creating.current = false
    }

    async function revoke(id: number): Promise<void> {
        if (!window.confirm(t('agents.revoke_confirm'))) return
        setProblems({})
        try {
            await keys.change(async () => {
                const left = await turns.take(() => revokeAgentKey(api, id))
                revoked.current = true

                return left
            })
            setMade((now) => (now?.key.id === id ? null : now))
        } catch (error) {
            setProblems({ revoke: errorText(error, 'write') })
        }
    }

    return (
        <>
            <div className="fb-agents__head">
                <h2 id={titleId} className="fb-slide-over__title">
                    {t('agents.title')}
                </h2>
            </div>

            <div className="fb-agents__body">
                <form className="fb-agents__form" onSubmit={(event) => void create(event)}>
                    <div className="fb-field">
                        <label className="fb-label" htmlFor={`${uid}-name`}>
                            {t('agents.name')}
                        </label>
                        <input
                            type="text"
                            id={`${uid}-name`}
                            className="fb-input"
                            value={name}
                            onChange={(event) => setName(event.currentTarget.value)}
                            maxLength={60}
                            aria-required
                            dir="auto"
                            autoComplete="off"
                        />
                        <Problem text={problems.name} />
                    </div>
                    {choice && (
                        <fieldset className="fb-field fb-fieldset">
                            <legend className="fb-label fb-legend">{t('agents.level')}</legend>
                            <div className="fb-agents__levels">
                                {levels.map((one) => (
                                    <label key={one} className="fb-type">
                                        <input type="radio" className="fb-type__input" name={`${uid}-level`} value={one} checked={one === level} onChange={() => setLevel(one)} />
                                        <span className="fb-type__card">
                                            <span className="fb-type-icon fb-type-icon--sm fb-type-icon--other" aria-hidden="true">
                                                <Icon name={LEVEL_ICONS[one]} />
                                            </span>
                                            <span className="fb-type__text">
                                                <span className="fb-type__label">{t(`agents.level_${one}`)}</span>
                                                <span className="fb-type__hint">{t(`agents.level_${one}_hint`)}</span>
                                            </span>
                                        </span>
                                    </label>
                                ))}
                            </div>
                            <Problem text={problems.level} />
                        </fieldset>
                    )}
                    <div>
                        <button type="submit" className="fb-btn fb-btn--primary">
                            {t('agents.create')}
                        </button>
                    </div>
                </form>

                {made !== null && (
                    <div key={made.key.id} ref={intoView} className="fb-agents__made">
                        <div className="fb-field">
                            <span className="fb-label">{t('agents.key')}</span>
                            <CopyBlock text={made.plain} />
                        </div>
                        <div className="fb-field">
                            <span className="fb-label">{t('agents.claude')}</span>
                            <CopyBlock text={made.command} code />
                        </div>
                        <div className="fb-field">
                            <span className="fb-label">{t('agents.json')}</span>
                            <CopyBlock text={made.json} code />
                        </div>
                    </div>
                )}

                <div className="fb-agents__own">
                    <h3 className="fb-label">{t('agents.keys')}</h3>
                    {keys.error !== null && <LoadFailed error={keys.error} onRetry={keys.reload} focus={closeButton} />}
                    {keys.data !== null && keys.data.length > 0 && (
                        <ul className="fb-agents__keys">
                            {keys.data.map((key) => (
                                <li key={key.id} className="fb-agents__key">
                                    <div className="fb-agents__about">
                                        <span className="fb-agents__name" dir="auto">
                                            {key.name}
                                        </span>
                                        {choice && <span className="fb-badge">{t(`agents.level_${key.level}`)}</span>}
                                        <span className="fb-agents__times">
                                            <RelativeTime iso={key.created_at} title={key.created_at ?? undefined} />
                                            {' · '}
                                            {key.last_used_at === null ? t('agents.never_used') : t('agents.used', { time: ago(key.last_used_at) })}
                                        </span>
                                    </div>
                                    <button type="button" className="fb-btn fb-btn--sm" onClick={() => void revoke(key.id)}>
                                        {t('agents.revoke')}
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}
                    {keys.data?.length === 0 && <p className="fb-muted">{t('agents.none')}</p>}
                    <Problem text={problems.revoke} />
                </div>
            </div>

            {/* Last, so the dialog opens with the focus on the name; it is drawn in the head. */}
            <button ref={closeButton} type="button" className="fb-icon-btn fb-agents__close" onClick={onClose}>
                <Icon name="x-mark" />
                <span className="fb-sr-only">{t('agents.close')}</span>
            </button>
        </>
    )
}

/** "Connect your agent": the developer's own keys. */
export function AgentKeys({ levels }: { levels: Levels }) {
    const { t } = useScreen()
    const titleId = useId()
    const opener = useRef<HTMLButtonElement>(null)
    const [open, setOpen] = useState(false)
    // Known before the next render: a double click makes one key, and the dialog waits for it, since it is shown only once.
    const creating = useRef(false)

    function close(): void {
        if (!creating.current) setOpen(false)
    }

    return (
        <div>
            <button ref={opener} type="button" className="fb-btn fb-btn--sm" onClick={() => setOpen(true)}>
                {t('agents.connect')}
            </button>
            <Dialog open={open} onClose={close} labelledBy={titleId} opener={opener} panelClass="fb-agents__panel">
                <Keys levels={levels} titleId={titleId} creating={creating} onClose={close} />
            </Dialog>
        </div>
    )
}
