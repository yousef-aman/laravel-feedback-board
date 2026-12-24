import { useContext } from 'react'
import type { RefObject } from 'react'
import { useScreen } from '../ScreenRoot'
import { RootContext } from '../Surface'
import { focusHeading } from '../useDialog'

interface LoadFailedProps {
    error: unknown
    onRetry: () => void
    /** Gets the focus of the button, which goes away when it is pressed. Without one the screen's `h1` does. */
    focus?: RefObject<HTMLElement | null> | undefined
}

/** What went wrong while something loaded, and a button to try again. */
export function LoadFailed({ error, onRetry, focus }: LoadFailedProps) {
    const { errorText, t } = useScreen()
    const root = useContext(RootContext)

    function retry(): void {
        if (focus === undefined) focusHeading(root?.current)
        else focus.current?.focus()
        onRetry()
    }

    return (
        <div className="fb-empty" role="alert">
            <p>{errorText(error, 'read')}</p>
            <button type="button" className="fb-btn fb-btn--sm" onClick={retry}>
                {t('screens.retry')}
            </button>
        </div>
    )
}
