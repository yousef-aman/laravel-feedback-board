import type { Attachment, TextFormat } from '../../core'
import { Markdown } from './Markdown'

/** What a person or the assistant wrote. `files` are those that came with it. */
export function Text({ text, format, files }: { text: string; format: TextFormat; files: readonly Attachment[] }) {
    if (format === 'markdown') return <Markdown text={text} files={files} />

    return (
        <p className="fb-prose" dir="auto">
            {text}
        </p>
    )
}
