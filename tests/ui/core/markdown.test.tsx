import { render } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import cases from '../../contract/markdown.json'
import type { Attachment } from '../../../ui/core'
import { parseMarkdown } from '../../../ui/core/markdown'
import { Markdown } from '../../../ui/react/parts/Markdown'

const BLOCKS = 'p, h1, h2, h3, h4, h5, h6, ul, ol, li, blockquote, pre, hr, table, thead, tbody, tr, th, td, div'

/** Spaces around blocks and the line end after a <br> show nothing, and the server writes some. */
function normal(root: Element): string {
    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT)
    const texts: Text[] = []
    while (walker.nextNode()) texts.push(walker.currentNode as Text)
    for (const text of texts) {
        if (text.parentElement?.closest('pre') !== null) continue
        const beside = (node: Node | null) => node === null || (node instanceof Element && node.matches(BLOCKS))
        if (text.previousSibling instanceof HTMLBRElement) text.data = text.data.replace(/^\n/, '')
        if (text.parentElement?.matches(BLOCKS) && beside(text.previousSibling)) text.data = text.data.replace(/^\n/, '')
        if (text.parentElement?.matches(BLOCKS) && beside(text.nextSibling)) text.data = text.data.replace(/\n$/, '')
    }
    for (const element of root.querySelectorAll('*')) {
        const attributes = [...element.attributes].sort((a, b) => a.name.localeCompare(b.name))
        for (const { name } of attributes) element.removeAttribute(name)
        for (const { name, value } of attributes) element.setAttribute(name, value)
    }

    return root.innerHTML
}

function fromServer(html: string): string {
    const root = document.createElement('div')
    root.innerHTML = html

    return normal(root)
}

function drawn(markdown: string, files: readonly Attachment[] = []): string {
    return normal(render(<Markdown text={markdown} files={files} />).container.firstElementChild as Element)
}

function table(...head: string[]): string {
    return `<table dir="ltr"><thead><tr>${head.map((cell) => `<th dir="auto">${cell}</th>`).join('')}</tr></thead></table>`
}

describe('Markdown', () => {
    it.each(cases)('draws $markdown as the server does', ({ markdown, html, attachments }) => {
        const files = attachments?.map((file) => ({ size: null, created_at: null, ...file }))
        expect(drawn(markdown, files)).toBe(fromServer(html))
    })

    // Not among the shared cases, since older versions of the server's library read them otherwise.
    it.each([
        ['- [x]done\n- [x] done', '<ul><li dir="auto">[x]done</li><li class="fb-md__task" dir="auto"><input type="checkbox" checked disabled> done</li></ul>'],
        ['a|b\n-|-\n- c|d', `${table('a', 'b')}<ul><li dir="auto">c|d</li></ul>`],
        ['> a|b\n> -|-\nc|d', `<blockquote dir="auto">${table('a', 'b')}</blockquote><p dir="auto">c|d</p>`],
        ['a|b\n-|-\n|\nc', `${table('a', 'b')}<p dir="auto">|<br>c</p>`],
        ['a|b\n-|-\n    c|d', `${table('a', 'b')}<pre dir="ltr"><code>c|d\n</code></pre>`],
        ['a|b\n    -|-', '<p dir="auto">a|b<br>-|-</p>'],
        ['a\n01. b', '<p dir="auto">a</p><ol><li dir="auto">b</li></ol>'],
        ['[a]: /b\n2. c', '<p dir="auto">2. c</p>'],
        ['-   a\n  - b', '<ul><li dir="auto">a</li><li dir="auto">b</li></ul>'],
        ['\\``a`', '<p dir="auto">`<code>a</code></p>'],
        ['[a](<b<) [c](<mailto:d>)', '<p dir="auto">[a](&lt;b&lt;) <a href="mailto:d">c</a></p>'],
        ['&#x30000; &#xd800;', '<p dir="auto">\u{30000} \ufffd</p>'],
    ])('reads %j as the standard says', (markdown, html) => {
        expect(drawn(markdown)).toBe(fromServer(html))
    })

    it('makes no link to an address the browser cannot open', () => {
        expect(drawn('[a](https://exa%20mple.com) <https://b:port>')).toBe('<p dir="auto">a https://b:port</p>')
    })

    it('leaves a text over 20,000 characters as it was written', () => {
        const long = `${'**a** '.repeat(4000)}\n<b>x</b>`

        expect(parseMarkdown(long)).toEqual([{ tag: 'p', props: { dir: 'auto' }, children: ['**a** '.repeat(4000), { tag: 'br', props: {}, children: [] }, '<b>x</b>'] }])
        expect(parseMarkdown(`${'😀'.repeat(19_990)} **a**`)).toEqual([
            { tag: 'p', props: { dir: 'auto' }, children: [`${'😀'.repeat(19_990)} `, { tag: 'strong', props: {}, children: ['a'] }] },
        ])
    })

    it.each([
        '*a **b ',
        '_a__b~~',
        '![[a](b',
        '[a](b "',
        '<a b="',
        '<!-- a ',
        '_www._',
        'a@a.',
        '>- ',
        '- a\n\n',
        '  - ```\n',
        '[a]: b "\n',
        'a|b\n-|-\n',
        '\\`',
    ])('reads a long run of %j in time', (piece) => {
        const start = performance.now()
        parseMarkdown(piece.repeat(Math.floor(20_000 / piece.length)))
        expect(performance.now() - start).toBeLessThan(1000)
    })

    it('stops a table that would fill up with empty cells, as the server does', () => {
        const [table] = parseMarkdown(`${'|a'.repeat(1000)}|\n${'|-'.repeat(1000)}|\n${'|b\n'.repeat(12)}`)
        const body = typeof table === 'object' ? table.children[1] : undefined
        expect(typeof body === 'object' ? body.children : []).toHaveLength(10)
    })
})
