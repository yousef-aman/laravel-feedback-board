import { Fragment } from 'react'
import type { Attachment, ContextRow, DeveloperReport } from '../../core'
import { Icon } from '../Icon'
import { EditableText, EditTools } from '../parts/EditText'
import type { SentText } from '../parts/EditText'
import { Thumb } from '../parts/Lightbox'
import { RelativeTime } from '../parts/RelativeTime'
import { Text } from '../parts/Text'
import { TypeIcon } from '../parts/TypeIcon'
import { useScreen } from '../ScreenRoot'

export function Headline({ report: { id, type, title, reporter, created_at }, titleId }: { report: DeveloperReport; titleId: string }) {
    const { t } = useScreen()

    return (
        // A `header` would be a second banner of the page: the dialog is drawn outside its `main`.
        <div className="fb-headline">
            <TypeIcon type={type} />
            <div className="fb-headline__text">
                <h2 id={titleId} className="fb-headline__title" dir="auto">
                    {title}
                </h2>
                <p className="fb-headline__sub">
                    <span>
                        #{id} · {t(`type.${type}`)} ·
                    </span>
                    <span>
                        {t('detail.sent_by')} <bdi>{reporter ?? t('activity.someone')}</bdi>
                    </span>
                    <RelativeTime iso={created_at} />
                </p>
            </div>
        </div>
    )
}

export function Description({ report }: { report: DeveloperReport }) {
    const { t } = useScreen()
    const { id, title, description, format, edited_at, editable, attachments, feed } = report
    const none = description === null || description.trim() === ''
    const ofComments = new Set(feed.flatMap((entry) => (entry.kind === 'comment' ? entry.attachments.map((file) => file.id) : [])))
    const files = attachments.filter((file) => !ofComments.has(file.id))
    const text: SentText = { kind: 'report', id, report: id, title, text: description ?? '', format, edited_at, editable, files }

    return (
        <section className="fb-section">
            <div className="fb-section-head">
                <h3 className="fb-section-title">
                    <Icon name="queue-list" />
                    {t('item.description')}
                </h3>
                <EditTools sent={text} />
            </div>
            <EditableText sent={text}>
                <Text text={none ? t('item.no_description') : description} format={none ? 'plain' : format} files={files} />
            </EditableText>
        </section>
    )
}

/** Every file of the report, those of comments and internal notes too. */
export function Gallery({ files }: { files: readonly Attachment[] }) {
    const { t } = useScreen()

    return files.length === 0 ? null : (
        <section className="fb-section">
            <h3 className="fb-section-title">
                <Icon name="paper-clip" />
                {t('board.attachments')} · {files.length}
            </h3>
            <ul className="fb-gallery">
                {files.map((file) => (
                    <li key={file.id} className="fb-gallery__item">
                        {file.image ? (
                            <Thumb attachment={file} />
                        ) : (
                            <a className="fb-gallery__file" href={file.url}>
                                <Icon name="document" />
                                <span className="fb-sr-only">{t('detail.download', { name: file.name })}</span>
                            </a>
                        )}
                        <span className="fb-gallery__name" dir="auto">
                            {file.name}
                        </span>
                        <RelativeTime iso={file.created_at} className="fb-gallery__time" />
                    </li>
                ))}
            </ul>
        </section>
    )
}

/** An address that came with a report or from an agent becomes a link only when it is one of the web. */
function WebLink({ href, text, wrap = false }: { href: string | null; text: string; wrap?: boolean }) {
    if (href === null || !/^https?:\/\//i.test(href)) return <span dir="ltr">{text}</span>

    return (
        <a className="fb-link" href={href} target="_blank" rel="noopener noreferrer" dir="ltr" style={wrap ? { overflowWrap: 'anywhere' } : undefined}>
            {text}
        </a>
    )
}

export function Context({ rows }: { rows: readonly ContextRow[] }) {
    const { t } = useScreen()

    return rows.length === 0 ? null : (
        <details className="fb-details fb-tech">
            <summary>{t('board.context')}</summary>
            <dl className="fb-context">
                {rows.map(({ field, value, href }) => (
                    <Fragment key={field}>
                        <dt>{t(`board.${field}`)}</dt>
                        <dd>
                            <WebLink href={href} text={value} />
                        </dd>
                    </Fragment>
                ))}
            </dl>
        </details>
    )
}

export function PullRequest({ url }: { url: string | null }) {
    const { t } = useScreen()

    return url === null ? null : (
        <p>
            {t('destinations.pull_request')}: <WebLink href={url} text={url} wrap />
        </p>
    )
}
