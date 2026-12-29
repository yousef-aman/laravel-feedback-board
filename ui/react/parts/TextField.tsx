import { useEffect, useImperativeHandle, useLayoutEffect, useRef, useState } from 'react'
import type { Ref, RefObject } from 'react'
import { imageUrls, loadedEditor, loadEditor, newImageKey } from '../../core'
import type { Attachment, Editor, EditorConfig, MountEditor, PlacedImage, Written } from '../../core'

export interface TextFieldHandle {
    focus: () => void
    /** Puts images between the lines. False while the field is a plain one, which holds none. */
    insert: (files: readonly File[]) => boolean
}

interface TextFieldProps {
    /** Null or absent: a plain text field. */
    editor: EditorConfig | null | undefined
    dir: 'ltr' | 'rtl'
    value: Written
    onChange: (value: Written) => void
    /** Takes files that were chosen, pasted or dropped in the text, and gives the images that go into it. */
    onFiles: (files: readonly File[]) => readonly File[]
    /** The files the text has on the server already. */
    files?: readonly Attachment[] | undefined
    id?: string | undefined
    label?: string | undefined
    labelledBy?: string | undefined
    describedBy?: string | undefined
    invalid?: boolean | undefined
    placeholder?: string | undefined
    readOnly?: boolean | undefined
    rows?: number | undefined
    className?: string | undefined
    /** Where the buttons go; above the text without it. */
    bar?: RefObject<HTMLElement | null> | undefined
    pickImages?: boolean | undefined
    autoFocus?: boolean | undefined
    control?: Ref<TextFieldHandle> | undefined
}

const NO_FILES: readonly Attachment[] = []

/** The editor for formatted texts, once it has loaded; a plain field until then, without it, and for a text it could not write back. */
function useEditor(config: EditorConfig | null | undefined, field: RefObject<HTMLTextAreaElement | null>): { mount: MountEditor | null; loading: boolean } {
    const url = config?.url
    const [mount, setMount] = useState<MountEditor | null>(() => (url === undefined ? null : loadedEditor(url)))
    const [loading, setLoading] = useState(url !== undefined && mount === null)

    useEffect(() => {
        if (url === undefined || !loading) return undefined

        let gone = false
        let stop = () => undefined as void
        const settle = (loaded: MountEditor | null) => {
            if (gone) return
            setMount(() => loaded)
            setLoading(false)
        }
        void loadEditor(url).then(
            (loaded) => {
                const area = field.current
                if (gone || area === null || area.readOnly || (area.getRootNode() as Document | ShadowRoot).activeElement !== area) {
                    settle(loaded)
                    return
                }
                // Not under the hands of somebody who writes: a phone would close its keyboard.
                const left = () => settle(loaded)
                area.addEventListener('blur', left, { once: true })
                stop = () => area.removeEventListener('blur', left)
            },
            () => settle(null),
        )

        return () => {
            gone = true
            stop()
        }
    }, [url, loading, field])

    return { mount, loading }
}

export function TextField({ editor: config, dir, value, onChange, onFiles, files = NO_FILES, id, label, labelledBy, describedBy, invalid, placeholder, readOnly = false, rows, className = '', bar, pickImages, autoFocus = false, control }: TextFieldProps) {
    const area = useRef<HTMLTextAreaElement>(null)
    const host = useRef<HTMLDivElement>(null)
    const editor = useRef<Editor | null>(null)
    const { mount, loading } = useEditor(config, area)
    const [unwritable, setUnwritable] = useState(false)
    const rich = mount !== null && !unwritable && config !== null && config !== undefined
    // The text the editor shows, so that only one from elsewhere is put into it.
    const shown = useRef(value.text)
    const previews = useRef(new Map<string, string>())
    const latest = useRef({ value, onChange, onFiles, files })
    useLayoutEffect(() => {
        latest.current = { value, onChange, onFiles, files }
    })

    useEffect(() => {
        const urls = previews.current

        return () => {
            for (const url of urls.values()) URL.revokeObjectURL(url)
            urls.clear()
        }
    }, [])

    function preview(key: string): string | null {
        const saved = imageUrls(latest.current.files).get(key) ?? previews.current.get(key)
        const image = latest.current.value.images.find((one) => one.key === key)
        if (saved !== undefined || image === undefined) return saved ?? null
        const url = URL.createObjectURL(image.file)
        previews.current.set(key, url)

        return url
    }

    /** Known before they are drawn, because the text is changed at once. */
    function keep(images: readonly File[]): readonly PlacedImage[] {
        const added = images.map((file) => ({ key: newImageKey(), file }))
        const { value: now } = latest.current
        latest.current.value = { ...now, images: [...now.images, ...added] }

        return added.map(({ key, file }) => ({ key, name: file.name }))
    }

    useLayoutEffect(() => {
        if (!rich || host.current === null) return undefined

        const { value: now } = latest.current
        shown.current = now.text
        const made = mount(host.current, {
            ...{ dir, placeholder, pickImages, label, labelledBy, describedBy, invalid },
            text: now.text,
            format: now.format,
            strings: config.strings,
            bar: bar?.current,
            imageUrl: preview,
            onChange: (text) => {
                shown.current = text
                const written: Written = { text, format: 'markdown', images: latest.current.value.images }
                latest.current.value = written
                latest.current.onChange(written)
            },
            onFiles: (chosen) => keep(latest.current.onFiles(chosen)),
        })
        editor.current = made
        if (made === null) setUnwritable(true)

        return () => {
            made?.destroy()
            editor.current = null
        }
        // The rest is told to the editor below, or stays as it is while the field is there.
    }, [rich, mount])

    useLayoutEffect(() => {
        if (editor.current === null || value.text === shown.current) return
        shown.current = value.text
        if (!editor.current.set(value.text, value.format)) setUnwritable(true)
    }, [value])

    useLayoutEffect(() => editor.current?.lock(readOnly), [readOnly, rich])
    useLayoutEffect(() => editor.current?.describe({ label, labelledBy, describedBy, invalid }), [label, labelledBy, describedBy, invalid, rich])

    const waiting = loading && value.format === 'markdown'
    useEffect(() => {
        if (autoFocus && !waiting) (editor.current ?? area.current)?.focus()
    }, [autoFocus, waiting])

    useImperativeHandle(control, () => ({
        focus: () => (editor.current ?? area.current)?.focus(),
        insert: (images) => {
            if (editor.current === null) return false
            editor.current.insert(keep(images))

            return true
        },
    }))

    if (rich) return <div ref={host} id={id} className={`fb-editor ${className}`.trim()} />

    return (
        <textarea
            ref={area}
            id={id}
            className={`fb-textarea ${className}`.trim()}
            value={value.text}
            onChange={(event) => onChange({ ...value, text: event.currentTarget.value })}
            readOnly={readOnly || waiting}
            rows={rows}
            dir="auto"
            placeholder={placeholder}
            {...{ 'aria-label': label, 'aria-describedby': describedBy }}
            {...(invalid === true ? { 'aria-invalid': true } : {})}
        />
    )
}
