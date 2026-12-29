import { history } from 'prosemirror-history'
import { keymap } from 'prosemirror-keymap'
import { Fragment, Slice } from 'prosemirror-model'
import type { Node } from 'prosemirror-model'
import { EditorState, Plugin, Selection } from 'prosemirror-state'
import { Decoration, DecorationSet, EditorView } from 'prosemirror-view'
import type { NodeView } from 'prosemirror-view'
import type { Editor, EditorOptions, FieldAttributes, MountEditor } from '../core/editor'
import { pastedFiles } from '../core/files'
import { keys, placeImages, setLink, shortcuts } from './commands'
import { icon } from './icons'
import { fromMarkdown, fromPlain } from './read'
import { isBlank, schema, webAddress } from './schema'
import { pastedParser } from './tables'
import { toolbar } from './toolbar'
import { toMarkdown } from './write'

export { overField } from './field'

const { nodes } = schema
const RTL = /[\u0590-\u08ff\ufb1d-\ufdfd\ufe70-\ufefc\u{10800}-\u{10fff}\u{1e800}-\u{1efff}]/u

/** The direction the first letter gives, as `dir="auto"` does; nothing for an empty line, which stays as the page is. */
function direction(block: Node): 'ltr' | 'rtl' | null {
    let text = block.isTextblock ? block.textContent : ''
    block.forEach((child) => {
        if (child.isTextblock && child.type !== nodes.code_block) text += child.textContent
    })
    const letter = /\p{L}/u.exec(text)?.[0]

    return letter === undefined ? null : RTL.test(letter) ? 'rtl' : 'ltr'
}

function directions(doc: Node): DecorationSet {
    const found: Decoration[] = []
    doc.descendants((node, pos, parent) => {
        const own = node.type === nodes.list_item || node.type === nodes.blockquote || (node.isTextblock && node.type !== nodes.code_block && parent === doc)
        const dir = own ? direction(node) : null
        if (dir !== null) found.push(Decoration.node(pos, pos + node.nodeSize, { dir }))
    })

    return DecorationSet.create(doc, found)
}

/** Below an image or code at the end there would be no place to write. */
function withLastLine(doc: Node): Node {
    const last = doc.lastChild

    return last === null || last.type === nodes.image || last.type === nodes.horizontal_rule || last.type === nodes.code_block || last.type === nodes.blockquote
        ? doc.copy(doc.content.addToEnd(nodes.paragraph.create()))
        : doc
}

function open(text: string, format: EditorOptions['format']): Node | null {
    const doc = format === 'markdown' ? fromMarkdown(text) : fromPlain(text)

    return doc && withLastLine(doc)
}

function without(fragment: Fragment, isGone: (node: Node) => boolean): Fragment {
    const kept: Node[] = []
    fragment.forEach((node) => {
        if (!isGone(node)) kept.push(node.copy(without(node.content, isGone)))
    })

    return Fragment.from(kept)
}

export const mountEditor: MountEditor = (host, options) => {
    const { strings, imageUrl, onChange } = options
    const first = open(options.text, options.format)
    if (first === null) return null

    let locked = false
    let attributes: FieldAttributes = options
    const place = (files: readonly File[], at?: number) => placeImages(options.onFiles(files), at)(view.state, view.dispatch)
    // Tab goes from the field before to the text, and then to its buttons, which are drawn above it.
    const mount = host.appendChild(document.createElement('div'))
    const bar = toolbar(options.bar ?? host.appendChild(document.createElement('div')), options, (files) => {
        place(files)
        view.focus()
    })

    const plugins = [
        shortcuts(),
        keymap(keys(bar.link)),
        history(),
        bar.plugin,
        new Plugin({
            props: { decorations: ({ doc }) => directions(doc) },
            appendTransaction: (_, __, { doc, tr }) => {
                const whole = withLastLine(doc)

                return whole === doc ? null : tr.insert(doc.content.size, nodes.paragraph.create())
            },
        }),
    ]
    const stateOf = (doc: Node) => EditorState.create({ doc, plugins, selection: Selection.atEnd(doc) })

    function imageView(node: Node, _: EditorView, getPos: () => number | undefined): NodeView {
        const name = String(node.attrs['name'])
        const url = imageUrl(String(node.attrs['key']))
        const figure = document.createElement('figure')
        figure.className = url === null ? 'fb-editor__image fb-editor__image--gone' : 'fb-editor__image'
        if (url === null) {
            figure.append(name)
        } else {
            const image = document.createElement('img')
            image.src = url
            image.alt = name
            image.className = 'fb-md__image'
            figure.append(image)
        }
        const remove = document.createElement('button')
        remove.type = 'button'
        remove.tabIndex = -1
        remove.className = 'fb-pending__remove'
        remove.setAttribute('aria-label', strings.remove_image)
        remove.append(icon('x-mark'))
        remove.addEventListener('click', () => {
            const pos = getPos()
            if (locked || pos === undefined) return
            view.dispatch(view.state.tr.delete(pos, pos + node.nodeSize))
            view.focus()
        })
        figure.append(remove)

        return { dom: figure, stopEvent: (event) => remove.contains(event.target as globalThis.Node), ignoreMutation: () => true }
    }

    const view: EditorView = new EditorView(
        { mount },
        {
            state: stateOf(first),
            editable: () => !locked,
            attributes: ({ doc }) => {
                const { label, labelledBy, describedBy, invalid } = attributes
                const { placeholder } = options

                return {
                    'class': 'fb-editor__area fb-md',
                    'role': 'textbox',
                    'aria-multiline': 'true',
                    'tabindex': '0',
                    ...(label === undefined ? {} : { 'aria-label': label }),
                    ...(labelledBy === undefined ? {} : { 'aria-labelledby': labelledBy }),
                    ...(describedBy === undefined ? {} : { 'aria-describedby': describedBy }),
                    ...(invalid === true ? { 'aria-invalid': 'true' } : {}),
                    ...(locked ? { 'aria-readonly': 'true' } : {}),
                    ...(placeholder === undefined ? {} : { 'aria-placeholder': placeholder, ...(isBlank(doc) ? { 'data-placeholder': placeholder } : {}) }),
                }
            },
            nodeViews: { image: imageView },
            dispatchTransaction: (transaction) => {
                const before = view.state.doc
                view.updateState(view.state.apply(transaction))
                if (!view.state.doc.eq(before)) onChange(toMarkdown(view.state.doc))
            },
            clipboardParser: pastedParser,
            clipboardTextParser: (text) => Slice.maxOpen(fromPlain(text).content),
            transformPasted: (slice) => {
                const content = without(slice.content, ({ type, attrs }) => type === nodes.image && imageUrl(String(attrs['key'])) === null)

                return content.size === slice.content.size ? slice : Slice.maxOpen(content)
            },
            handleDOMEvents: {
                // A phone's keyboard inserts several copied lines at once, and the browser then leaves the cursor in the wrong place.
                beforeinput: (_, event) => {
                    if (event.inputType !== 'insertText' || event.data?.includes('\n') !== true) return false
                    event.preventDefault()

                    return view.pasteText(event.data)
                },
            },
            handlePaste: (_, event) => {
                // As in a text field: beside a text, a picture is only a picture of that text.
                const text = event.clipboardData?.getData('text/plain') ?? ''
                const files = text === '' ? pastedFiles(event.clipboardData, null, new Date()) : null
                if (files !== null) {
                    place(files)

                    return true
                }
                // Its colours say nothing here, and as formatted text its lines would lose how far they stand in.
                if (event.clipboardData?.types.includes('vscode-editor-data') === true) return view.pasteText(text)
                const { empty, $from, $to } = view.state.selection
                const href = empty || !$from.sameParent($to) || !/^(https?:\/\/|www\.)\S+$/i.test(text.trim()) ? null : webAddress(text)

                return href !== null && setLink(href)(view.state, view.dispatch)
            },
            handleDrop: (_, event) => {
                const files = Array.from(event.dataTransfer?.files ?? [])
                // An image that is moved within the text can bring its file too.
                if (files.length === 0 || view.dragging !== null) return false
                place(files, view.posAtCoords({ left: event.clientX, top: event.clientY })?.pos)

                return true
            },
        },
    )
    const editor: Editor = {
        set(text, format) {
            const doc = open(text, format)
            if (doc !== null) view.updateState(stateOf(doc))

            return doc !== null
        },
        insert: (images) => {
            placeImages(images)(view.state, view.dispatch)
        },
        remove(key) {
            const { tr, doc } = view.state
            doc.descendants((node, pos) => {
                if (node.type === nodes.image && node.attrs['key'] === key) tr.delete(tr.mapping.map(pos), tr.mapping.map(pos + node.nodeSize))
            })
            if (tr.docChanged) view.dispatch(tr.setMeta('addToHistory', false))
        },
        focus: () => view.focus(),
        lock(now) {
            locked = now
            bar.lock(now)
            view.setProps({})
        },
        describe(now) {
            attributes = now
            view.setProps({})
        },
        destroy() {
            view.destroy()
            bar.destroy()
            host.replaceChildren()
        },
    }

    return editor
}
