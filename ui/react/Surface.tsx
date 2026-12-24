import { createContext, useContext } from 'react'
import type { ReactNode, RefObject } from 'react'
import { createPortal } from 'react-dom'

/** Set by a custom element around a screen: it brings the stylesheet and `.fb-scope`, and dialogs are drawn in `overlay`. */
export interface Surface {
    overlay: HTMLElement
}

export const SurfaceContext = createContext<Surface | null>(null)

/** The element a screen is drawn in, where a dialog looks for the heading. */
export const RootContext = createContext<RefObject<HTMLElement | null> | null>(null)

export function Overlay({ children }: { children: ReactNode }) {
    const surface = useContext(SurfaceContext)

    return surface === null ? <>{children}</> : createPortal(children, surface.overlay)
}
