import type { Mark, Node } from 'prosemirror-model'
import { describe, expect, it } from 'vitest'
import { plainAsMarkdown } from '../../../ui/core/escape'
import { parseMarkdown } from '../../../ui/core/markdown'
import type { MarkdownNode } from '../../../ui/core/markdown'
import { fromMarkdown, fromPlain } from '../../../ui/editor/read'
import { schema } from '../../../ui/editor/schema'
import { encoded } from '../../../ui/core/inline'
import { toMarkdown } from '../../../ui/editor/write'

const { nodes, marks } = schema

/** Readers make a link of a bare address, so it makes no difference whether it is one here. */
const isBare = (text: string, href: string) => [text, `http://${text}`, `mailto:${text}`].some((address) => encoded(address) === encoded(href))

/** What a reader sees: every letter with its marks. Marks on spaces and spaces at the ends of lines show nothing. */
function seen(node: Node): unknown {
    if (node.type === nodes.image) return ['image', node.attrs['key'], String(node.attrs['name']).trim()]
    if (node.type === nodes.code_block) return ['code', node.attrs['language'], node.textContent]
    if (node.type === nodes.horizontal_rule) return ['rule']
    if (node.inlineContent) {
        const lines: string[][] = [[]]
        node.forEach((child) => {
            if (child.type === nodes.hard_break) lines.push([])
            const names = child.marks.filter(({ type, attrs }) => type !== marks.link || attrs['title'] !== '' || !isBare(child.text ?? '', String(attrs['href']))).map((mark) => (mark.type === marks.link ? `link ${String(mark.attrs['href'])} ${String(mark.attrs['title'])}` : mark.type.name)).sort()
            for (const char of child.text ?? '') lines[lines.length - 1]?.push(/\p{Z}/u.test(char) ? ' ' : [char, ...names].join('|'))
        })
        const texts = lines.map((line) => line.join('\u0001').replace(/^[ \u0001]+|[ \u0001]+$/g, ''))

        return texts.join('\n').split(/\n\n+/).map((text) => text.replace(/^\n|\n$/g, '')).filter((text) => text !== '').map((text) => [node.type.name, node.attrs['level'], text])
    }

    const children: unknown[] = []
    node.forEach((child) => {
        const one = seen(child)
        if (child.inlineContent && child.type !== nodes.code_block) children.push(...(one as unknown[]))
        else if (child.type !== nodes.blockquote || (one as unknown[]).length > 2) children.push(one)
    })

    return [node.type.name, node.attrs['start'], ...children]
}

/** The letters of a line with their marks, as `parseMarkdown` gives them to the screens. */
function shown(content: readonly MarkdownNode[], active: readonly string[] = []): string[] {
    return content.flatMap((node) => {
        if (typeof node === 'string') return Array.from(node, (char) => (/\s/.test(char) ? ' ' : [char, ...active].join('|')))
        const name = { p: '', a: `link ${encoded(String(node.props['href']))}`, del: 'strike' }[node.tag] ?? node.tag

        return shown(node.children, name === '' ? active : [...active, name].sort())
    })
}

/** The same numbers every time. */
function dice(seed: number): (below: number) => number {
    let state = seed

    return (below) => {
        state = (state + 0x6d2b79f5) | 0
        let mixed = Math.imul(state ^ (state >>> 15), state | 1)
        mixed ^= mixed + Math.imul(mixed ^ (mixed >>> 7), mixed | 61)

        return ((mixed ^ (mixed >>> 14)) >>> 0) % below
    }
}

const WORDS = [
    'a', 'word', 'نص', 'الطلب:', '"x"', '(b)', 'snake_case', '_', '__', '*', '**', '~', '~~', '`', '``', '\\', '\\*', '[', ']', '[x]', '!', '#', '##', '-', '---', '+', '1.', '12)', '=', '==', '>', '<b>', '</b>', '<', '&', '&amp;', '&#42;',
    '|', '|-|', ':-', '😀', '…', 'https://a.co/x_y_z', 'https://a.co/a*b', 'https://a.co.', 'www.a.co/_b_', 'me@a.co', 'é', 'َ', '中文', '$5', '5%', 'image:abcd1234', '[a]:', '![a](b)', 'C:\\dir', '\u00a0', '   ',
] as const

function randomDoc(roll: (below: number) => number): Node {
    const pick = <T,>(from: readonly T[]) => from[roll(from.length)] as T
    const someMarks = (): Mark[] => {
        const chosen: Mark[] = []
        if (roll(8) === 0) chosen.push(marks.link.create({ href: pick(['https://b.co/', 'https://b.co/(x)_y_?a=1&amp;b', 'mailto:me@b.co']), title: pick(['', 'T "q" \\']) }))
        for (const type of [marks.strong, marks.em, marks.strike, marks.code]) if (roll(4) === 0) chosen.push(type.create())

        return chosen
    }
    const text = () => schema.text(pick(WORDS) + pick(['', '', ' ', '.', ' b']), someMarks())
    const paragraph = () => nodes.paragraph.create(null, Array.from({ length: roll(6) }, () => (roll(7) === 0 ? nodes.hard_break.create() : text())))
    const block = (depth: number): Node => {
        const kind = roll(depth > 2 ? 5 : 9)
        if (kind < 3) return paragraph()
        if (kind === 3) return nodes.image.create({ key: pick(['abcd1234', 'k7k7k7k7']), name: pick(['a.png', 'a [b] \\ *c*.png', '']) })
        if (kind === 4) return roll(2) === 0 ? nodes.heading.create({ level: 1 + roll(6) }, [schema.text(pick(WORDS), someMarks()), schema.text(' #')]) : nodes.horizontal_rule.create()
        if (kind === 5) return nodes.blockquote.create(null, content(depth + 1))
        if (kind === 6) return nodes.code_block.create({ language: pick(['', 'php']) }, schema.text(pick(['a\n\n  b', '```\nx\n```', '- `a`'])))
        const items = Array.from({ length: 1 + roll(3) }, () => nodes.list_item.create(null, [paragraph(), ...(roll(2) === 0 ? content(depth + 1) : [])]))

        return kind === 7 ? nodes.bullet_list.create(null, items) : nodes.ordered_list.create({ start: pick([1, 1, 3]) }, items)
    }
    const content = (depth: number): Node[] => Array.from({ length: 1 + roll(3) }, () => block(depth))

    return nodes.doc.create(null, content(0))
}

describe('the text of the editor as Markdown', () => {
    it.each([
        ['1. افتح **الطلبات**\n\n2. اضغط حفظ:\n\n   ![save.png](image:abcd1234)\n\n3. شاهد'],
        ['### Steps\n\nFirst line\nsecond line\n\n- a\n- b\n  - c\n\n> quoted\n>\n> twice'],
        ['See https://a.co/x_y_z and [the page](https://b.co/ "Page"), or me@a.co.'],
        ['snake_case 2 * 3 `code` ~~old~~ *new*'],
        ['```php\necho 1;\n```'],
    ])('keeps %j as it is', (markdown) => {
        expect(toMarkdown(fromMarkdown(markdown) as Node)).toBe(markdown)
    })

    it.each([
        ['1. not a list\n# nor a heading\n> - +\na|b\n-|-', '1\\. not a list\n\\# nor a heading\n\\> - +\na|b\n\\-|-'],
        ['*a* _b_ `c` [d](e) <b>x</b> &amp; C:\\dir', '\\*a\\* \\_b\\_ \\`c\\` \\[d](e) \\<b>x\\</b> \\&amp; C:\\dir'],
        [' a  \n\n\n\n b\nc', 'a\n\nb\nc'],
    ])('reads the plain text %j as itself', (plain, markdown) => {
        expect(toMarkdown(fromPlain(plain))).toBe(markdown)
        expect(seen(fromMarkdown(markdown) as Node)).toEqual(seen(fromPlain(plain)))
        expect(seen(fromMarkdown(plainAsMarkdown(plain)) as Node)).toEqual(seen(fromPlain(plain)))
    })

    it.each([
        ['key:\n  nested:\n    deep: 1\n\tat line 2', 'key:\n\u00a0 nested:\n\u00a0\u00a0\u00a0 deep: 1\n\u00a0\u00a0\u00a0 at line 2'],
        ['a\n\n    b\n  - c', 'a\n\n\u00a0\u00a0\u00a0 b\n\u00a0 - c'],
        [' a\n b', 'a\nb'],
    ])('keeps how far the lines of %j stand in', (plain, markdown) => {
        expect(toMarkdown(fromPlain(plain))).toBe(markdown)
        expect(toMarkdown(fromMarkdown(markdown) as Node)).toBe(markdown)
        expect(parseMarkdown(markdown).flatMap((block) => (typeof block === 'string' ? [] : block.children)).filter((node) => typeof node === 'string').join('\n').replace(/\n+/g, '\n')).toBe(markdown.replace(/\n+/g, '\n'))
    })

    it.each([
        ['Go to https://a.co/x.', 'Go to https://a.co/x.'],
        ['(https://a.co/x)', '(https://a.co/x)'],
        ['me@a.co, please', 'me@a.co, please'],
        ['at\n\u00a0 https://a.co/x*y z*', 'at\n\u00a0 https://a.co/x*y z\\*'],
        ['www.a.co now', 'www.a.co now'],
        ['نص<https://a.co/x>', 'نص[https://a.co/x](https://a.co/x)'],
        ['الرابط:[https://a.co/x](https://a.co/x)', 'الرابط:[https://a.co/x](https://a.co/x)'],
        ['**Go to [https://a.co/x](https://a.co/x) now**', '**Go to https://a.co/x now**'],
        ['See [https://a.co/نص](https://a.co/%D9%86%D8%B5)', 'See https://a.co/نص'],
        ['[https://a.co/x](https://a.co/x "Page")', '[https://a.co/x](https://a.co/x "Page")'],
        ['[`https://a.co/x`](https://a.co/x)', '[`https://a.co/x`](https://a.co/x)'],
        ['الرابط:<https://a.co/?a=1>', 'الرابط:[https://a.co/?a=1](https://a.co/?a=1)'],
        ['[see https\\://a.co/?a=1](https://b.co/)', '[see https\\://a.co/?a=1](https://b.co/)'],
    ])('writes the link of %j the short way only where it stays one', (markdown, written) => {
        expect(toMarkdown(fromMarkdown(markdown) as Node)).toBe(written)
        expect(shown(parseMarkdown(written))).toEqual(shown(parseMarkdown(markdown)))
    })

    it('keeps a link that shows its own address, whatever stands around it', () => {
        const roll = dice(11)
        const pick = <T,>(from: readonly T[]) => from[roll(from.length)] as T
        const some = () => [marks.strong, marks.em, marks.strike, marks.code].filter(() => roll(5) === 0).map((type) => type.create())
        const word = () => schema.text(pick(['', ' ', ' ']) + pick(['a', 'الرابط', '.', ',', '،', '(', ')', ':', '/', '*', '_', '~', '`', '-', '…', 'x_', '1']) + pick(['', ' ', ' ']), some())
        const address = () => {
            const [text, href] = pick([['https://a.co/x', 'https://a.co/x'], ['https://a.co/', 'https://a.co/'], ['https://a.co/x_y_', 'https://a.co/x_y_'], ['www.a.co/x', 'http://www.a.co/x'], ['www.a.co', 'http://www.a.co'], ['https://a.co/?a=1&b[]=2', 'https://a.co/?a=1&b%5B%5D=2'], ['me@a.co', 'mailto:me@a.co'], ['https://a.co/نص', 'https://a.co/%D9%86%D8%B5']] as const)

            return schema.text(text, [marks.link.create({ href }), ...some()])
        }
        for (let round = 0; round < 5000; round++) {
            const line = Array.from({ length: 1 + roll(3) }, () => [...Array.from({ length: roll(3) }, word), address(), ...Array.from({ length: roll(3) }, word)]).flat()
            const doc = nodes.doc.create(null, nodes.paragraph.create(null, line))
            const meant = line.flatMap(({ text, marks }) => Array.from(text ?? '', (char) => (char === ' ' ? ' ' : [char, ...marks.map((mark) => (mark.type.name === 'link' ? `link ${encoded(String(mark.attrs['href']))}` : mark.type.name)).sort()].join('|'))))
            const markdown = toMarkdown(doc)
            const tidy = (chars: readonly string[]) => chars.join('\n').replace(/^[ \n]+|[ \n]+$/g, '')
            if (tidy(shown(parseMarkdown(markdown))) !== tidy(meant)) expect(shown(parseMarkdown(markdown)), `${markdown}\n${doc.toString()}`).toEqual(meant)
            const again = toMarkdown(fromMarkdown(markdown) as Node)
            expect(tidy(shown(parseMarkdown(again))), 'opened and saved').toBe(tidy(meant))
        }
    }, 30_000)

    it('leaves out what stands empty', () => {
        expect(toMarkdown(fromPlain(''))).toBe('')
        expect(toMarkdown(nodes.doc.create(null, [nodes.paragraph.create(), nodes.heading.create(), nodes.paragraph.create(null, schema.text('  '))]))).toBe('')
        expect(toMarkdown(fromMarkdown('1.\n2. b') as Node)).toBe('1.\n2. b')
    })

    it.each([['a|b\n-|-\n1|2'], ['- [x] done'], ['![a](https://a.co/b.png)'], ['[![a](image:abcd1234)](https://a.co)'], ['**![a](image:abcd1234)**']])('does not open %j, which it could not write back', (markdown) => {
        expect(fromMarkdown(markdown)).toBeNull()
    })

    it('reads whatever it writes', () => {
        const roll = dice(7)
        for (let round = 0; round < 3000; round++) {
            const doc = randomDoc(roll)
            const markdown = toMarkdown(doc)
            const back = fromMarkdown(markdown)
            const [found, meant] = [back === null ? null : seen(back), seen(doc)]
            if (JSON.stringify(found) !== JSON.stringify(meant)) expect(found, `${JSON.stringify(markdown)}\n${doc.toString()}`).toEqual(meant)
            // Marks that part at a space may join once, and then nothing changes any more.
            const again = toMarkdown(back as Node)
            expect(toMarkdown(fromMarkdown(again) as Node), 'written again').toBe(again)
        }
    }, 30_000)
})
