import type { MarkType, NodeType } from 'prosemirror-model'
import { Plugin } from 'prosemirror-state'
import type { Command, EditorState } from 'prosemirror-state'
import type { EditorView } from 'prosemirror-view'
import type { EditorOptions } from '../core/editor'
import { bold, hasMark, heading, inHeading, italic, linkAround, listAround, setLink, toggleList, unlink } from './commands'
import { icon } from './icons'
import { schema, webAddress } from './schema'

const { nodes, marks } = schema

function element<Tag extends keyof HTMLElementTagNameMap>(tag: Tag, className: string, attributes: Readonly<Record<string, string>> = {}): HTMLElementTagNameMap[Tag] {
    const made = document.createElement(tag)
    made.className = className
    for (const [name, value] of Object.entries(attributes)) made.setAttribute(name, value)

    return made
}

export interface Toolbar {
    plugin: Plugin
    /** Opens or closes the row for the address of a link. */
    link: Command
    lock: (locked: boolean) => void
    destroy: () => void
}

/** The buttons above the text. One of them is in the order of Tab, and the arrow keys move between them. */
export function toolbar(host: HTMLElement, { strings, dir, pickImages = false }: EditorOptions, onFiles: (files: readonly File[]) => void): Toolbar {
    let view: EditorView | null = null
    const bar = element('div', 'fb-editor__bar', { 'role': 'toolbar', 'aria-label': strings.label })
    const refreshes: ((state: EditorState) => void)[] = []

    function run(command: Command): void {
        if (view === null || !view.editable) return
        command(view.state, view.dispatch, view)
        view.focus()
    }

    function button(name: Parameters<typeof icon>[0], label: string, press: () => void): HTMLButtonElement {
        const made = element('button', 'fb-editor__btn', { 'type': 'button', 'aria-label': label, 'title': label, 'tabindex': bar.childElementCount === 0 ? '0' : '-1' })
        made.append(icon(name))
        // The text keeps the focus and its selection, and a phone its keyboard.
        made.addEventListener('mousedown', (event) => event.preventDefault())
        made.addEventListener('click', press)
        bar.append(made)

        return made
    }

    function toggle(name: Parameters<typeof icon>[0], label: string, command: Command, isOn: (state: EditorState) => boolean): void {
        const made = button(name, label, () => run(command))
        refreshes.push((state) => {
            made.setAttribute('aria-pressed', String(isOn(state)))
            made.setAttribute('aria-disabled', String(!command(state)))
        })
    }

    const marked = (type: MarkType) => (state: EditorState) => hasMark(state, type)
    const listed = (type: NodeType) => (state: EditorState) => listAround(state)?.type === type
    toggle('bold', strings.bold, bold, marked(marks.strong))
    toggle('italic', strings.italic, italic, marked(marks.em))
    toggle('h3', strings.heading, heading, inHeading)
    toggle('numbered-list', strings.numbered, toggleList(nodes.ordered_list), listed(nodes.ordered_list))
    toggle('list-bullet', strings.bullets, toggleList(nodes.bullet_list), listed(nodes.bullet_list))

    const row = element('div', 'fb-editor__link')
    row.hidden = true
    // Not a "url" field: the browser would check it as a part of the form around it.
    const address = element('input', 'fb-input', { 'type': 'text', 'inputmode': 'url', 'dir': 'ltr', 'aria-label': strings.link_address, 'placeholder': 'https://', 'autocapitalize': 'off', 'autocomplete': 'off', 'spellcheck': 'false' })
    const save = element('button', 'fb-btn fb-btn--sm', { type: 'button' })
    save.textContent = strings.link_save
    const remove = element('button', 'fb-editor__btn', { 'type': 'button', 'aria-label': strings.link_remove, 'title': strings.link_remove })
    remove.append(icon('link-slash'))
    row.append(address, save, remove)

    const linkButton = button('link', strings.link, () => {
        if (view?.editable === true) link(view.state)
    })
    linkButton.setAttribute('aria-expanded', 'false')
    refreshes.push((state) => {
        linkButton.setAttribute('aria-pressed', String(linkAround(state) !== null))
        linkButton.setAttribute('aria-disabled', String(!state.selection.$from.parent.type.allowsMarkType(marks.link)))
    })

    function show(open: boolean): void {
        row.hidden = !open
        linkButton.setAttribute('aria-expanded', String(open))
        address.removeAttribute('aria-invalid')
    }

    function link(state: EditorState): boolean {
        if (!state.selection.$from.parent.type.allowsMarkType(marks.link)) return false
        if (!row.hidden) {
            show(false)
            view?.focus()

            return true
        }
        const around = linkAround(state)
        address.value = around?.href ?? ''
        remove.hidden = around === null
        show(true)
        address.focus()
        address.select()

        return true
    }

    function apply(): void {
        const href = webAddress(address.value)
        if (href === null && address.value.trim() !== '') {
            address.setAttribute('aria-invalid', 'true')
            address.focus()
            return
        }
        show(false)
        run(href === null ? unlink : setLink(href))
    }

    save.addEventListener('click', apply)
    remove.addEventListener('click', () => {
        show(false)
        run(unlink)
    })
    row.addEventListener('keydown', (event) => {
        if (event.isComposing) return
        if (event.key === 'Enter' && event.target === address) {
            // Else it sends the form around the text.
            event.preventDefault()
            apply()
        } else if (event.key === 'Escape') {
            event.preventDefault()
            event.stopPropagation()
            show(false)
            view?.focus()
        }
    })

    if (pickImages) {
        const files = element('input', '', { type: 'file', accept: 'image/*', multiple: '', tabindex: '-1' })
        files.hidden = true
        files.addEventListener('change', () => {
            onFiles(Array.from(files.files ?? []))
            files.value = ''
        })
        button('photo', strings.image, () => {
            if (view?.editable === true) files.click()
        })
        host.append(files)
    }

    bar.addEventListener('keydown', (event) => {
        const buttons = Array.from(bar.children) as HTMLElement[]
        const at = buttons.indexOf(event.target as HTMLElement)
        const forward = dir === 'rtl' ? 'ArrowLeft' : 'ArrowRight'
        const steps: Readonly<Record<string, number>> = { ArrowLeft: forward === 'ArrowLeft' ? at + 1 : at - 1, ArrowRight: forward === 'ArrowRight' ? at + 1 : at - 1, Home: 0, End: buttons.length - 1 }
        const next = buttons[((steps[event.key] ?? -1) + buttons.length) % buttons.length]
        if (at === -1 || next === undefined || !(event.key in steps)) return
        event.preventDefault()
        next.focus()
    })
    bar.addEventListener('focusin', (event) => {
        for (const one of Array.from(bar.children)) one.setAttribute('tabindex', one === event.target ? '0' : '-1')
    })

    host.append(bar, row)

    return {
        link,
        plugin: new Plugin({
            view: (made) => {
                view = made
                const refresh = (state: EditorState) => {
                    for (const one of refreshes) one(state)
                }
                refresh(made.state)

                return { update: ({ state }) => refresh(state) }
            },
        }),
        lock: (locked) => {
            if (locked) show(false)
            for (const one of Array.from(bar.children) as HTMLButtonElement[]) one.disabled = locked
        },
        destroy: () => host.replaceChildren(),
    }
}
