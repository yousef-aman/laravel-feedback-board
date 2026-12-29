import { useCallback, useEffect, useRef } from 'react'

/** Whether nothing has the focus, as after what had it is gone. */
export function isFocusFree(near: Node): boolean {
    const { activeElement } = near.getRootNode() as Document | ShadowRoot

    return activeElement === null || activeElement === document.body
}

/** For a button whose form stands in its place for a while: when it is back it takes the focus, which the form had. */
export function useFocusOnReturn(gone = false) {
    const away = useRef(gone)

    return useCallback((button: HTMLButtonElement | null) => {
        if (button !== null && away.current && isFocusFree(button)) button.focus({ preventScroll: true })
        away.current = button === null
    }, [])
}

/** For a button that is disabled while it sends: browsers take the focus from it then. It gets it back, unless the person has gone on. */
export function useFocusBack(busy: boolean) {
    const button = useRef<HTMLButtonElement>(null)
    useEffect(() => {
        if (!busy) return undefined

        return () => {
            if (document.activeElement === document.body) button.current?.focus({ preventScroll: true })
        }
    }, [busy])

    return button
}
