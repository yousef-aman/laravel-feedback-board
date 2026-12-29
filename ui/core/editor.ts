import type { TextFormat } from './contract'

export interface EditorStrings {
    label: string
    bold: string
    italic: string
    heading: string
    numbered: string
    bullets: string
    link: string
    link_address: string
    link_save: string
    link_remove: string
    image: string
    remove_image: string
}

/** Where the editor for formatted texts is loaded from, once somebody writes. Null in an app that stores no formats. */
export interface EditorConfig {
    url: string
    strings: EditorStrings
}

/** An image to put between the lines, by the key the text names it with. */
export interface PlacedImage {
    key: string
    name: string
}

/** What a field tells about itself; the ids are those of elements in the same root. */
export interface FieldAttributes {
    label?: string | undefined
    labelledBy?: string | undefined
    describedBy?: string | undefined
    invalid?: boolean | undefined
}

export interface EditorOptions extends FieldAttributes {
    text: string
    format: TextFormat
    dir: 'ltr' | 'rtl'
    strings: EditorStrings
    placeholder?: string | undefined
    /** Where the buttons go; above the text without it. */
    bar?: HTMLElement | null | undefined
    /** Whether the buttons include one for images. */
    pickImages?: boolean | undefined
    /** Where an image is shown from; null for a key that is not known here. */
    imageUrl: (key: string) => string | null
    /** The text as Markdown after each change by the person. */
    onChange: (markdown: string) => void
    /** Files that were chosen, pasted or dropped: gives those that go into the text. */
    onFiles: (files: readonly File[]) => readonly PlacedImage[]
}

export interface Editor {
    /** False when the text holds something the editor could not write back, such as a table. The old text stays then. */
    set: (text: string, format: TextFormat) => boolean
    insert: (images: readonly PlacedImage[]) => void
    /** Takes out an image that was refused, so that an undo does not bring it back. */
    remove: (key: string) => void
    focus: () => void
    lock: (locked: boolean) => void
    describe: (attributes: FieldAttributes) => void
    destroy: () => void
}

/** Null for a text that `set` would refuse. */
export type MountEditor = (host: HTMLElement, options: EditorOptions) => Editor | null

const loads = new Map<string, Promise<MountEditor>>()
const loaded = new Map<string, MountEditor>()

/** The editor, when it is here already. */
export function loadedEditor(url: string): MountEditor | null {
    return loaded.get(url) ?? null
}

export function loadEditor(url: string): Promise<MountEditor> {
    const load =
        loads.get(url) ??
        (import(/* @vite-ignore */ /* webpackIgnore: true */ new URL(url, document.baseURI).href) as Promise<{ mountEditor: MountEditor }>).then(({ mountEditor }) => {
            loaded.set(url, mountEditor)

            return mountEditor
        })
    loads.set(url, load)
    // Without it people write plain text, and the next field asks again.
    load.catch(() => loads.delete(url))

    return load
}
