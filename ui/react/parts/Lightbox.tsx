import { createContext, useCallback, useContext, useRef, useState } from 'react'
import type { ReactNode } from 'react'
import { Icon } from '../Icon'
import { useScreen } from '../ScreenRoot'
import { Overlay } from '../Surface'
import { useDialog } from '../useDialog'

interface Picture {
    name: string
    url: string
}

const LightboxContext = createContext<((picture: Picture, opener: HTMLElement) => void) | null>(null)

/** Shows the pictures of the thumbs inside it in full size. */
export function LightboxProvider({ children }: { children: ReactNode }) {
    const { t } = useScreen()
    const [picture, setPicture] = useState<Picture | null>(null)
    const panel = useRef<HTMLDivElement>(null)
    const opener = useRef<HTMLElement | null>(null)
    const close = useCallback(() => setPicture(null), [])
    const enlarge = useCallback((next: Picture, from: HTMLElement) => {
        opener.current = from
        setPicture(next)
    }, [])
    useDialog(picture !== null, close, panel, opener)

    return (
        <LightboxContext.Provider value={enlarge}>
            {children}
            {picture !== null && (
                <Overlay>
                    <div
                        ref={panel}
                        className="fb-lightbox"
                        role="dialog"
                        aria-modal="true"
                        aria-label={t('images.preview')}
                        onClick={(event) => event.target === event.currentTarget && close()}
                    >
                        <div className="fb-lightbox__bar">
                            <button type="button" className="fb-round-btn" onClick={close}>
                                <Icon name="x-mark" />
                                <span className="fb-sr-only">{t('images.close')}</span>
                            </button>
                            <span className="fb-lightbox__name" dir="auto">
                                {picture.name}
                            </span>
                            <a className="fb-btn fb-btn--sm" download href={picture.url}>
                                <Icon name="arrow-down-tray" />
                                {t('images.download')}
                            </a>
                        </div>
                        <img className="fb-lightbox__img" alt="" src={picture.url} />
                    </div>
                </Overlay>
            )}
        </LightboxContext.Provider>
    )
}

/** Shows a picture in full size, or null where nothing can. */
export function useLightbox() {
    return useContext(LightboxContext)
}

export function Thumb({ attachment }: { attachment: Picture }) {
    const { t } = useScreen()
    const enlarge = useLightbox()

    return (
        <button type="button" className="fb-thumb" onClick={(event) => enlarge?.(attachment, event.currentTarget)}>
            <img loading="lazy" decoding="async" src={attachment.url} alt="" />
            <span className="fb-sr-only">{t('images.enlarge', { name: attachment.name })}</span>
        </button>
    )
}
