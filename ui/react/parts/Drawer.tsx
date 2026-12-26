import { useRef } from 'react'
import type { ReactNode, RefObject } from 'react'
import { Overlay } from '../Surface'
import { useDialog } from '../useDialog'

interface ModalProps {
    open: boolean
    /** Escape and a click on the backdrop. */
    onClose: () => void
    /** The id of the heading inside. */
    labelledBy: string
    /** What opened it, and gets the focus back. Without one, or when it is gone, the screen's `h1` does. */
    opener?: RefObject<HTMLElement | null> | undefined
    id?: string | undefined
    children: ReactNode
}

function Modal({ name, modifier = '', panelClass = '', open, onClose, labelledBy, opener, id, children }: ModalProps & { name: string; modifier?: string; panelClass?: string }) {
    const panel = useRef<HTMLDivElement>(null)
    useDialog(open, onClose, panel, opener)
    if (!open) return null

    return (
        <Overlay>
            <div className={`${name} ${modifier}`.trim()} id={id}>
                <div className={`${name}__backdrop`} onClick={onClose} />
                <div ref={panel} className={`${name}__panel ${panelClass}`.trim()} role="dialog" aria-modal="true" aria-labelledby={labelledBy}>
                    {children}
                </div>
            </div>
        </Overlay>
    )
}

/** The panel at the inline end of the page. */
export function Drawer({ wide = false, ...modal }: ModalProps & { wide?: boolean }) {
    return <Modal name="fb-slide-over" modifier={wide ? 'fb-slide-over--wide' : ''} {...modal} />
}

/** The dialog in the middle of the page. */
export function Dialog({ panelClass = '', ...modal }: ModalProps & { panelClass?: string }) {
    return <Modal name="fb-dialog" panelClass={panelClass} {...modal} />
}
