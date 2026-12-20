import { useEffect, useRef } from 'react'
import type { RefObject } from 'react'

const TABBABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'

function tabbables(panel: HTMLElement): HTMLElement[] {
    return Array.from(panel.querySelectorAll<HTMLElement>(TABBABLE))
}

export function useDialog(open: boolean, close: () => void, panel: RefObject<HTMLElement | null>, launcher: RefObject<HTMLElement | null>): void {
    const latestClose = useRef(close)
    useEffect(() => {
        latestClose.current = close
    })

    useEffect(() => {
        const element = panel.current
        if (!open || element === null) return undefined

        // Not document.activeElement: Safari and Firefox on macOS do not focus a clicked button.
        const opener = launcher.current
        const root = document.documentElement
        const overflow = root.style.overflow
        const paddingRight = root.style.paddingRight
        const scrollbar = window.innerWidth - root.clientWidth
        root.style.overflow = 'hidden'
        if (scrollbar > 0) root.style.paddingRight = `${scrollbar}px`
        tabbables(element)[0]?.focus()

        const onKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                latestClose.current()
                return
            }
            if (event.key !== 'Tab') return

            const items = tabbables(element)
            const first = items[0]
            const last = items[items.length - 1]
            if (first === undefined || last === undefined) return
            const active = document.activeElement
            const outside = !element.contains(active)
            if (event.shiftKey && (outside || active === first)) {
                event.preventDefault()
                last.focus()
            } else if (!event.shiftKey && (outside || active === last)) {
                event.preventDefault()
                first.focus()
            }
        }
        document.addEventListener('keydown', onKeyDown)

        return () => {
            document.removeEventListener('keydown', onKeyDown)
            root.style.overflow = overflow
            root.style.paddingRight = paddingRight
            if (opener !== null && opener.isConnected) opener.focus()
        }
    }, [open, panel, launcher])
}
