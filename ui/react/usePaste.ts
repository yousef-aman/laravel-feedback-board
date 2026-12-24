import { useEffect, useRef } from 'react'
import type { RefObject } from 'react'
import { isOnTop } from './useDialog'

/** Safari sends `paste` into a shadow root only while a text field there has the focus: else its host or the body gets it. */
export function usePaste(area: RefObject<HTMLElement | null>, pasted: (event: ClipboardEvent, target: EventTarget | null) => void): void {
    const latest = useRef(pasted)
    useEffect(() => {
        latest.current = pasted
    })

    useEffect(() => {
        const listen = (event: ClipboardEvent): void => {
            const element = area.current
            if (element === null || event.defaultPrevented) return
            const path = event.composedPath()
            const nowhere = path[0] === document.body || path[0] === (element.getRootNode() as ShadowRoot).host
            if (path.includes(element) || (nowhere && isOnTop(element))) latest.current(event, path[0] ?? null)
        }
        document.addEventListener('paste', listen)

        return () => document.removeEventListener('paste', listen)
    }, [area])
}
