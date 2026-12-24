import type { AuthorRole } from '../../core'
import { Markdown } from './Markdown'

/** An AI author writes Markdown; what people write stays as it is. */
export function CommentBody({ comment }: { comment: { role: AuthorRole; body: string } }) {
    if (comment.role === 'ai') return <Markdown text={comment.body} />

    return (
        <p className="fb-prose" dir="auto">
            {comment.body}
        </p>
    )
}
