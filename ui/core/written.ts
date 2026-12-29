import type { TextFormat } from './contract'
import { plainAsMarkdown } from './escape'
import { mentionedKeys } from './images'

/** An image between the lines of a text that is still being written. */
export interface InlineImage {
    key: string
    file: File
}

/** A text as it is being written. An image that was taken out again stays among the images, for an undo. */
export interface Written {
    text: string
    format: TextFormat
    images: readonly InlineImage[]
}

/** A file on its way: `key` when it stands in the text. */
export interface OutgoingFile {
    file: File
    key?: string | undefined
}

export const BLANK: Written = { text: '', format: 'plain', images: [] }

export function isEmpty({ text }: Written): boolean {
    return text.trim() === ''
}

/** The images that stand in the text, in its order. */
export function imagesIn({ text, images }: Written): readonly InlineImage[] {
    return [...mentionedKeys(text)].flatMap((key) => images.filter((image) => image.key === key))
}

/** The text with a plain one below it. */
export function withBelow(written: Written, plain: string): Written {
    if (isEmpty(written)) return { ...BLANK, text: plain }

    return { ...written, text: `${written.text}\n\n${written.format === 'markdown' ? plainAsMarkdown(plain) : plain}` }
}
