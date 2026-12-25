import { useEffect, useId, useRef, useState } from 'react'
import type { FormEvent } from 'react'
import { createAgentKey, listAgentKeys, ReportApiError, revokeAgentKey } from '../../core'
import type { AgentLevel, IssuedAgentKey } from '../../core'
import { Dialog } from '../parts/Drawer'
import { LoadFailed } from '../parts/LoadFailed'
import { RelativeTime } from '../parts/RelativeTime'
import { useScreen } from '../ScreenRoot'
import { useLoad } from '../useLoad'
import { CopyBlock } from './CopyBlock'
import { refusalOf } from './labels'
import { takeTurns } from './turns'

type Levels = readonly AgentLevel[]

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
            <h2 id={titleId} className="fb-label">
                {t('agents.title')}
            </h2>

            <form className="fb-field" onSubmit={(event) => void create(event)}>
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
                {choice && (
                    <fieldset className="fb-field fb-fieldset">
                        <legend className="fb-label">{t('agents.level')}</legend>
                        {levels.map((one) => (
                            <label key={one} className="fb-agents__level">
                                <input type="radio" name={`${uid}-level`} value={one} checked={one === level} onChange={() => setLevel(one)} />
                                <span>{t(`agents.level_${one}`)}</span>
                                <span className="fb-muted">{t(`agents.level_${one}_hint`)}</span>
                            </label>
                        ))}
                        <Problem text={problems.level} />
                    </fieldset>
                )}
                <div>
                    <button type="submit" className="fb-btn fb-btn--sm">
                        {t('agents.create')}
                    </button>
                </div>
            </form>

            {made !== null && (
                <>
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
                </>
            )}

            <div className="fb-field">
                <span className="fb-label">{t('agents.keys')}</span>
                {keys.error !== null && <LoadFailed error={keys.error} onRetry={keys.reload} focus={closeButton} />}
                {keys.data !== null && keys.data.length > 0 && (
                    <ul className="fb-agents__keys">
                        {keys.data.map((key) => (
                            <li key={key.id} className="fb-agents__key">
                                <span dir="auto">{key.name}</span>
                                <span className="fb-muted">
                                    <RelativeTime iso={key.created_at} title={key.created_at ?? undefined} />
                                    {' · '}
                                    {key.last_used_at === null ? t('agents.never_used') : t('agents.used', { time: ago(key.last_used_at) })}
                                    {choice && ` · ${t(`agents.level_${key.level}`)}`}
                                </span>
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

            <div>
                <button ref={closeButton} type="button" className="fb-btn fb-btn--sm" onClick={onClose}>
                    {t('agents.close')}
                </button>
            </div>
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
