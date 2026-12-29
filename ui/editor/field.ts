import type { TextFormat } from '../core/contract'
import type { Editor, EditorOptions, FieldAttributes, PlacedImage } from '../core/editor'
import { newImageKey } from '../core/images'
import { whenLeft } from '../core/left'
import type { OutgoingFile } from '../core/written'
import { mountEditor } from '.'

export interface FieldOptions extends Pick<EditorOptions, 'dir' | 'strings' | 'pickImages' | 'bar'> {
    format: TextFormat
    /** Where the images are that the text has already, by key. */
    images: Readonly<Record<string, string>>
    /** Whether the editor stands in place of the field now. */
    onShown: (shown: boolean) => void
    /** The person changed the text, which is Markdown from then on. */
    onChange: () => void
    /** Files to upload. One with a key stands in the text already. Null where a text takes none. */
    onFiles: ((files: readonly OutgoingFile[]) => void) | null
}

export interface FieldEditor {
    /** A text that somebody else put into the field. */
    set: (text: string, format: TextFormat) => void
    /** Puts images where the cursor is. False while the plain field is there, which holds none. */
    insert: (files: readonly File[]) => boolean
    /** Takes an image out again that was refused. */
    remove: (key: string) => void
    destroy: () => void
}

/** What the page changes on the field while the editor stands in its place. */
const FOLLOWED = ['aria-invalid', 'aria-describedby', 'readonly']

/**
 * Puts the editor over a text field of a page that is not React's. The field goes on holding the text, and tells of
 * every change with its `input` event.
 */
export function overField(field: HTMLTextAreaElement, host: HTMLElement, options: FieldOptions): FieldEditor {
    const { onShown, onChange, onFiles } = options
    const previews = new Map<string, string>()
    let editor: Editor | null = null
    let shown = ''

    const labels = () => Array.from(field.labels)
    const attributes = (): FieldAttributes => ({
        // Without the sign of a field that has to be filled in.
        label: labels()[0]?.textContent.replace(/\*\s*$/, '').trim(),
        describedBy: field.getAttribute('aria-describedby') ?? undefined,
        invalid: field.getAttribute('aria-invalid') === 'true',
    })
    const observer = new MutationObserver(() => {
        editor?.describe(attributes())
        editor?.lock(field.readOnly)
    })
    const focus = () => editor?.focus()

    function place(files: readonly File[]): readonly PlacedImage[] {
        if (onFiles === null) return []
        const outgoing = files.map((file): OutgoingFile => (file.type.startsWith('image/') ? { file, key: newImageKey() } : { file }))
        const placed = outgoing.flatMap(({ file, key }) => {
            if (key === undefined) return []
            previews.set(key, URL.createObjectURL(file))

            return [{ key, name: file.name }]
        })
        // Once the images are in the text: what goes up may bring it along.
        queueMicrotask(() => onFiles(outgoing))

        return placed
    }

    function leave(): void {
        if (editor === null) return
        editor.destroy()
        editor = null
        observer.disconnect()
        for (const label of labels()) label.removeEventListener('click', focus)
        Reflect.deleteProperty(field, 'focus')
        onShown(false)
    }

    function enter(format: TextFormat): void {
        const { dir, strings, pickImages, bar, images } = options
        // A page that comes back from the history can bring what an earlier editor left there.
        host.replaceChildren()
        bar?.replaceChildren()
        shown = field.value
        editor = mountEditor(host, {
            ...{ dir, strings, pickImages, bar, format, ...attributes() },
            text: shown,
            placeholder: field.placeholder || undefined,
            imageUrl: (key) => images[key] ?? previews.get(key) ?? null,
            onChange: (text) => {
                shown = text
                field.value = text
                field.dispatchEvent(new Event('input', { bubbles: true }))
                onChange()
            },
            onFiles: place,
        })
        if (editor === null) return

        editor.lock(field.readOnly)
        observer.observe(field, { attributeFilter: FOLLOWED })
        for (const label of labels()) label.addEventListener('click', focus)
        // What leads to a wrong field focuses the one that is hidden now.
        field.focus = focus
        onShown(true)
    }

    // What the text took itself is not taken again by the form around it.
    const taken = (event: Event) => {
        if (event.defaultPrevented) event.stopPropagation()
    }
    host.addEventListener('paste', taken)
    host.addEventListener('drop', taken)

    // Not under the hands of somebody who writes: a phone would close its keyboard.
    const stop = whenLeft(field, () => enter(options.format))

    return {
        set(text, format) {
            const same = text.replace(/\r\n?/g, '\n')
            if (editor === null || same === shown) return
            shown = same
            if (!editor.set(same, format)) leave()
        },
        insert(files) {
            if (editor === null) return false
            editor.insert(place(files))
            editor.focus()

            return true
        },
        remove: (key) => editor?.remove(key),
        destroy() {
            stop()
            leave()
            host.removeEventListener('paste', taken)
            host.removeEventListener('drop', taken)
            for (const url of previews.values()) URL.revokeObjectURL(url)
            previews.clear()
        },
    }
}
