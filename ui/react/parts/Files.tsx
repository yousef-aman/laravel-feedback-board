import type { Attachment } from '../../core'
import { Icon } from '../Icon'
import { Thumb } from './Lightbox'

/** The files of a report or a comment: images as thumbs, the others as links. */
export function Files({ files }: { files: readonly Attachment[] }) {
    const images = files.filter(({ image }) => image)
    const documents = files.filter(({ image }) => !image)

    return (
        <>
            {images.length > 0 && (
                <div className="fb-thumbs">
                    {images.map((image) => (
                        <Thumb key={image.id} attachment={image} />
                    ))}
                </div>
            )}
            {documents.length > 0 && (
                <ul className="fb-doc-links">
                    {documents.map(({ id, name, url }) => (
                        <li key={id}>
                            <a className="fb-doc-link" href={url}>
                                <Icon name="paper-clip" />
                                <span dir="auto">{name}</span>
                            </a>
                        </li>
                    ))}
                </ul>
            )}
        </>
    )
}
