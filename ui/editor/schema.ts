import { Schema } from 'prosemirror-model'
import type { DOMOutputSpec, Node } from 'prosemirror-model'

const LEVELS = [1, 2, 3, 4, 5, 6]

/** What a formatted text can hold here. Directions are not in it: `directions` sets them from the letters. */
export const schema = new Schema({
    nodes: {
        doc: { content: 'block+' },
        paragraph: { group: 'block', content: 'inline*', parseDOM: [{ tag: 'p' }], toDOM: () => ['p', 0] },
        heading: {
            group: 'block',
            content: 'text*',
            attrs: { level: { default: 3 } },
            defining: true,
            parseDOM: LEVELS.map((level) => ({ tag: `h${level}`, attrs: { level } })),
            toDOM: (node) => [`h${String(node.attrs['level'])}`, 0],
        },
        bullet_list: { group: 'block', content: 'list_item+', parseDOM: [{ tag: 'ul' }], toDOM: () => ['ul', 0] },
        ordered_list: {
            group: 'block',
            content: 'list_item+',
            attrs: { start: { default: 1 } },
            parseDOM: [{ tag: 'ol', getAttrs: (list) => ({ start: Math.max(0, (list as HTMLOListElement).start) }) }],
            toDOM: (node) => (node.attrs['start'] === 1 ? ['ol', 0] : ['ol', { start: String(node.attrs['start']) }, 0]),
        },
        list_item: { content: 'paragraph block*', defining: true, parseDOM: [{ tag: 'li' }], toDOM: () => ['li', 0] },
        blockquote: { group: 'block', content: 'block+', defining: true, parseDOM: [{ tag: 'blockquote' }], toDOM: () => ['blockquote', 0] },
        code_block: {
            group: 'block',
            content: 'text*',
            marks: '',
            code: true,
            defining: true,
            attrs: { language: { default: '' } },
            parseDOM: [{ tag: 'pre', preserveWhitespace: 'full' }],
            toDOM: () => ['pre', { dir: 'ltr' }, ['code', 0]],
        },
        horizontal_rule: { group: 'block', parseDOM: [{ tag: 'hr' }], toDOM: () => ['hr'] },
        image: {
            group: 'block',
            attrs: { key: {}, name: { default: '' } },
            draggable: true,
            parseDOM: [
                {
                    tag: 'img[data-fb-image]',
                    getAttrs: (image) => ({ key: image.getAttribute('data-fb-image'), name: image.getAttribute('alt') ?? '' }),
                },
            ],
            toDOM: (node) => ['img', { 'data-fb-image': String(node.attrs['key']), alt: String(node.attrs['name']) }],
        },
        text: { group: 'inline' },
        hard_break: { group: 'inline', inline: true, selectable: false, linebreakReplacement: true, parseDOM: [{ tag: 'br' }], toDOM: () => ['br'] },
    },
    // The order in which marks stand inside each other, the outermost first.
    marks: {
        link: {
            attrs: { href: {}, title: { default: '' } },
            inclusive: false,
            parseDOM: [
                {
                    tag: 'a[href]',
                    getAttrs: (link) => {
                        const href = webAddress(link.getAttribute('href') ?? '')

                        return href === null ? false : { href, title: '' }
                    },
                },
            ],
            toDOM: (mark): DOMOutputSpec => ['a', { href: String(mark.attrs['href']) }, 0],
        },
        strong: {
            parseDOM: [
                { tag: 'strong' },
                { tag: 'b', getAttrs: (element) => (/^(normal|[1-5]\d\d)$/.test(element.style.fontWeight) ? false : null) },
                { style: 'font-weight', getAttrs: (weight) => (/^(bold(er)?|[6-9]\d{2,})$/.test(weight) ? null : false) },
            ],
            toDOM: () => ['strong', 0],
        },
        em: { parseDOM: [{ tag: 'em' }, { tag: 'i' }, { style: 'font-style=italic' }], toDOM: () => ['em', 0] },
        strike: { parseDOM: [{ tag: 'del' }, { tag: 's' }, { tag: 'strike' }, { style: 'text-decoration=line-through' }], toDOM: () => ['del', 0] },
        code: { code: true, parseDOM: [{ tag: 'code' }], toDOM: () => ['code', 0] },
    },
})

/** What a person typed as an address, or null when it cannot be one: "example.com" gets its https. */
export function webAddress(typed: string): string | null {
    const text = typed.trim()
    if (text === '' || /\s/.test(text)) return null
    if (/^mailto:[^@]+@[^@]+$/i.test(text)) return text
    if (/^[^@/:]+@[^@/:]+\.[^@/:]+$/.test(text)) return `mailto:${text}`
    const full = /^[a-z][a-z0-9+.-]*:(?!\d)/i.test(text) ? text : `https://${text.replace(/^\/\//, '')}`
    try {
        const { protocol, hostname, href } = new URL(full)
        const named = hostname.includes('.') || hostname === 'localhost' || full === text

        return (protocol === 'http:' || protocol === 'https:') && hostname !== '' && named ? href : null
    } catch {
        return null
    }
}

export function isBlank(doc: Node): boolean {
    return doc.childCount === 1 && doc.firstChild?.type === schema.nodes.paragraph && doc.firstChild.childCount === 0
}
