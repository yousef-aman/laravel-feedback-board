import { useScreen } from '../ScreenRoot'

/** How long ago something was, true to the minute; nothing for no time. */
export function RelativeTime({ iso, className, title }: { iso: string | null; className?: string | undefined; title?: string | undefined }) {
    const { ago } = useScreen()

    return iso === null ? null : (
        <time className={className} dateTime={iso} title={title}>
            {ago(iso)}
        </time>
    )
}
