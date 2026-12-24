import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { isSignedOut, ReportApiError } from '../core'

type Key = string | number | null

/** One opening of a key. Its requests run one after another, so an older answer never replaces a newer one. */
interface Opening {
    key: Key
    busy: Promise<unknown>
}

interface State<T> {
    opening: Opening | null
    data: T | null
    error: unknown
    loading: boolean
    guesses: readonly ((data: T) => T)[]
}

export interface Loaded<T> {
    /** The last document the server gave, with the guesses of the changes on their way; null before the first. */
    data: T | null
    /** Why the last load failed; null when it did not, or when a newer document came since. */
    error: unknown
    loading: boolean
    /** Loads again and keeps the old data until the answer, or for good when it fails; but not for who is signed out by now. */
    reload: () => void
    /** Puts a document in place, or changes the one there is. */
    set: (next: T | ((data: T) => T)) => void
    /**
     * Runs a write that answers with the new document. `guess` shows the expected result at once; it goes
     * away with the answer. A refusal that brings the current document shows that one, then rejects.
     */
    change: (write: () => Promise<T>, guess?: (data: T) => T) => Promise<T>
}

const EMPTY: { data: null; error: unknown; guesses: [] } = { data: null, error: null, guesses: [] }

export function useLoad<T extends object>(key: Key, load: () => Promise<T>): Loaded<T> {
    const [state, setState] = useState<State<T>>({ opening: null, loading: false, ...EMPTY })
    const opening = useRef<Opening | null>(null)
    const latestLoad = useRef(load)
    useEffect(() => {
        latestLoad.current = load
    })

    const patch = useCallback((of: Opening | null, change: (state: State<T>) => Partial<State<T>>) => {
        setState((current) => (current.opening === of ? { ...current, ...change(current) } : current))
    }, [])

    const queue = useCallback((of: Opening, action: () => Promise<T>) => {
        const result = of.busy.then(action)
        of.busy = result.catch(() => {})

        return result
    }, [])

    const reload = useCallback(() => {
        const current = opening.current
        if (current === null) return
        patch(current, () => ({ loading: true, error: null }))
        queue(current, () => latestLoad.current()).then(
            (data) => patch(current, () => ({ loading: false, data })),
            (error: unknown) => patch(current, () => ({ ...(isSignedOut(error) ? EMPTY : {}), loading: false, error })),
        )
    }, [patch, queue])

    useEffect(() => {
        // Strict Mode runs this twice, and reading a report marks it as read.
        if ((opening.current?.key ?? null) === key) return
        opening.current = key === null ? null : { key, busy: Promise.resolve() }
        setState({ opening: opening.current, loading: false, ...EMPTY })
        reload()
    }, [key, reload])

    // A browser can bring a page back as it was left, for somebody else or for nobody by now.
    useEffect(() => {
        const returned = ({ persisted }: PageTransitionEvent) => {
            if (persisted) reload()
        }
        window.addEventListener('pageshow', returned)

        return () => window.removeEventListener('pageshow', returned)
    }, [reload])

    const set = useCallback(
        (next: T | ((data: T) => T)) =>
            patch(opening.current, ({ data }) => {
                if (typeof next !== 'function') return { data: next, error: null }

                return data === null ? {} : { data: next(data) }
            }),
        [patch],
    )

    const change = useCallback(
        async (write: () => Promise<T>, guess?: (data: T) => T) => {
            const current = opening.current
            if (current === null) return write()

            const mine = guess === undefined ? null : (data: T) => guess(data)
            const settle = (data: T | null) =>
                patch(current, ({ guesses }) => ({ ...(data === null ? {} : { data, error: null }), guesses: guesses.filter((other) => other !== mine) }))
            if (mine !== null) patch(current, ({ guesses }) => ({ guesses: [...guesses, mine] }))
            try {
                const data = await queue(current, write)
                settle(data)

                return data
            } catch (error) {
                settle(error instanceof ReportApiError ? (error.data as T | null) : null)
                throw error
            }
        },
        [patch, queue],
    )

    return useMemo(() => {
        const current: Omit<State<T>, 'opening'> = (state.opening?.key ?? null) === key ? state : { ...EMPTY, loading: key !== null }

        return {
            data: current.guesses.reduce<T | null>((data, guess) => (data === null ? null : guess(data)), current.data),
            error: current.error,
            loading: current.loading,
            reload,
            set,
            change,
        }
    }, [state, key, reload, set, change])
}
