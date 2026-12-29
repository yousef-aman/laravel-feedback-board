import { EditorState, TextSelection } from 'prosemirror-state'
import type { Command, Plugin } from 'prosemirror-state'
import { describe, expect, it } from 'vitest'
import { bold, heading, keys, linkAround, placeImages, setLink, shortcuts, toggleList, unlink } from '../../../ui/editor/commands'
import { fromMarkdown } from '../../../ui/editor/read'
import { schema } from '../../../ui/editor/schema'
import { toMarkdown } from '../../../ui/editor/write'

const { nodes } = schema
const PICTURE = { key: 'abcd1234', name: 'cart.png' }
const IMAGE = '![cart.png](image:abcd1234)'

/** A document with the cursor at `¦`, or with what is between two of them selected. */
function stateOf(markdown: string): EditorState {
    const doc = fromMarkdown(markdown)
    if (doc === null) throw new Error('Not a text of the editor')
    let state = EditorState.create({ doc, schema })
    const places: number[] = []
    state.doc.descendants((node, pos) => {
        for (const { index } of (node.text ?? '').matchAll(/¦/g)) places.push(pos + index)
    })
    const [from = 0, to = from + 1] = places
    const { tr } = state
    for (const place of [...places].reverse()) tr.delete(place, place + 1)
    state = state.apply(tr)

    return state.apply(state.tr.setSelection(TextSelection.create(state.doc, from, places.length > 1 ? to - 1 : from)))
}

/** The text after a command, with the cursor. */
function after(markdown: string, ...commands: Command[]): string {
    let state = stateOf(markdown)
    for (const command of commands) command(state, (tr) => (state = state.apply(tr)))
    const { from, to } = state.selection
    const { tr } = state
    tr.insertText('¦', to)
    if (from !== to) tr.insertText('¦', from)

    return toMarkdown(tr.doc)
}

/** The text after somebody has typed this, letter by letter. */
function typed(text: string, markdown = '¦'): string {
    const plugin: Plugin = shortcuts()
    let state = stateOf(markdown)
    const view = {
        composing: false,
        get state() {
            return state
        },
        dispatch: (tr: EditorState['tr']) => (state = state.apply(tr)),
    }
    for (const letter of text) {
        const { from, to } = state.selection
        const handled = plugin.props.handleTextInput?.call(plugin, view as never, from, to, letter, () => state.tr)
        if (handled !== true) state = state.apply(state.tr.insertText(letter, from, to))
    }

    return toMarkdown(state.doc)
}

const press = (key: string): Command => keys(() => false)[key] as Command
const enter = press('Enter')

describe('marks and headings', () => {
    it('makes what is selected bold, and plain again', () => {
        expect(after('One ¦two¦ three', bold)).toBe('One ¦**two¦** three')
        expect(after('One ¦**two¦** three', bold)).toBe('One ¦two¦ three')
    })

    it('turns a line into a heading and back', () => {
        expect(after('Ti¦tle', heading)).toBe('### Ti¦tle')
        expect(after('# Ti¦tle', heading)).toBe('Ti¦tle')
    })

    it('takes only the lines that are selected', () => {
        expect(after('One¦\ntwo\nthree', heading)).toBe('### One¦\n\ntwo\nthree')
        expect(after('One\n¦two\nthree', heading)).toBe('One\n\n### ¦two\n\nthree')
        expect(after('One\nt¦wo\nth¦ree', heading)).toBe('One\n\n### t¦wo\n\n### th¦ree')
        expect(after('- One¦\n  two', heading)).toBe('- One¦\n  two')
        expect(typed('# ', '¦One\ntwo\nthree')).toBe('# One\n\ntwo\nthree')
    })

    it('makes code of a text and keeps its lines', () => {
        expect(typed('```', '¦const a = 1\nconst b = 2')).toBe('```\nconst a = 1\nconst b = 2\n```')
    })

    it('joins only the next line to a heading', () => {
        expect(after('# Title\n\n¦one\ntwo', press('Backspace'))).toBe('# Title¦one\n\ntwo')
        expect(after('# Title¦\n\none\ntwo', press('Delete'))).toBe('# Title¦one\n\ntwo')
        expect(after('# Ti¦tle\n\none\nt¦wo\nthree', press('Backspace')).replace(/[\s#¦]/g, '')).toBe('Tiwothree')
        expect(after('```\na\n```\n\n¦one\ntwo', press('Backspace'))).toBe('```\na¦one\ntwo\n```')
    })
})

describe('lists', () => {
    const numbered = toggleList(nodes.ordered_list as never)
    const bullets = toggleList(nodes.bullet_list as never)

    it.each([
        ['every selected line', 'O¦ne\n\nTwo¦', numbered, '1. O¦ne\n2. Two¦'],
        ['the other kind', '1. One\n2. Tw¦o', bullets, '- One\n- Tw¦o'],
        ['none again', '- One¦', bullets, 'One¦'],
        ['a heading', '### On¦e', numbered, '1. On¦e'],
    ])('makes a list of %s', (_, before, command, expected) => {
        expect(after(before, command)).toBe(expected)
    })

    it('starts the next item with Enter, and leaves the list from an empty one', () => {
        expect(after('1. One¦', enter)).toBe('1. One\n2. ¦')
        expect(after('1. One¦', enter, enter)).toBe('1. One\n\n¦')
    })

    it('starts the next item from the empty line below an image', () => {
        expect(after('1. One¦', placeImages([PICTURE]), enter)).toBe(`1. One\n\n   ${IMAGE}\n\n2. ¦`)
    })
})

describe('links', () => {
    it('go on what is selected, or are the address itself', () => {
        expect(after('See ¦here¦ now', setLink('https://a.co/'))).toBe('See ¦[here](https://a.co/)¦ now')
        expect(after('See ¦', setLink('https://a.co/x'))).toBe('See https://a.co/x¦')
        expect(after('Ask ¦', setLink('mailto:me@a.co'))).toBe('Ask me@a.co¦')
    })

    it('change, and go, as a whole from inside', () => {
        expect(after('See [he¦re](https://a.co/) now', setLink('https://b.co/'))).toBe('See [he¦re](https://b.co/) now')
        expect(after('See [he¦re](https://a.co/) now', unlink)).toBe('See he¦re now')
    })

    it('are found with another mark inside, and not beside another link', () => {
        expect(linkAround(stateOf('[a **b¦c** d](https://a.co/)'))).toEqual({ from: 1, to: 7, href: 'https://a.co/' })
        expect(linkAround(stateOf('[a](https://a.co/)[b¦c](https://b.co/)'))).toEqual({ from: 2, to: 4, href: 'https://b.co/' })
        expect(linkAround(stateOf('Pla¦in'))).toBeNull()
    })
})

describe('images', () => {
    it.each([
        ['at the start of a line, above it', '¦After', `${IMAGE}\n\n¦After`],
        ['at its end, below it', 'Before¦', `Before\n\n${IMAGE}\n\n¦`],
        ['in the middle, between its halves', 'Before¦ After', `Before\n\n${IMAGE}\n\n¦ After`],
        ['on an empty line, in its place', '¦', `${IMAGE}\n\n¦`],
        ['instead of what is selected', 'One ¦two¦', `One\n\n${IMAGE}\n\n¦`],
        ['in a step, under its text', '1. One¦\n2. Two', `1. One\n\n   ${IMAGE}\n\n   ¦\n\n2. Two`],
        ['in a new step, under the one before', '1. One\n2. ¦', `1. One\n\n   ${IMAGE}\n\n2. ¦`],
        ['in a new step after a picture, in it', `1. ${IMAGE}\n2. ¦`, `1. ${IMAGE}\n\n2. ${IMAGE}\n\n   ¦`],
        ['in the first step, in it', '1. ¦', `1. ${IMAGE}\n\n   ¦`],
        ['below code', '```\ncode¦\n```', `\`\`\`\ncode\n\`\`\`\n\n${IMAGE}\n\n¦`],
    ])('go %s', (_, before, expected) => {
        expect(after(before, placeImages([PICTURE])).replace(/ +$/gm, '')).toBe(expected.replace(/ +$/gm, ''))
    })

    it('go in one after the other', () => {
        expect(after('Before¦', placeImages([PICTURE, { key: 'efgh5678', name: 'b.png' }]))).toBe(`Before\n\n${IMAGE}\n\n![b.png](image:efgh5678)\n\n¦`)
        expect(placeImages([])(stateOf('Before¦'))).toBe(false)
    })
})

describe('signs that are typed', () => {
    it.each([
        ['1. One', '1. One'],
        ['3- Three', '3. Three'],
        ['٢. اثنان', '2. اثنان'],
        ['۴) چهار', '4. چهار'],
        ['- One', '- One'],
        ['• One', '- One'],
        ['> Said', '> Said'],
        ['## Title', '## Title'],
        ['A **bold** word', 'A **bold** word'],
        ['An *important* word', 'An *important* word'],
        ['~~old~~ new', '~~old~~ new'],
        ['Run `composer install` now', 'Run `composer install` now'],
    ])('become the format at once: %s', (text, expected) => {
        expect(typed(text)).toBe(expected)
    })

    it.each([
        ['2 * 3 * 4', '2 * 3 * 4'],
        ['a*b*c', 'a\\*b\\*c'],
        ['snake_case_name', 'snake_case_name'],
        ['In 2026. Yes', 'In 2026. Yes'],
    ])('stay signs: %s', (text, expected) => {
        expect(typed(text)).toBe(expected)
    })
})

it('leaves Tab to the page', () => {
    expect(Object.keys(keys(() => false)).filter((key) => key.includes('Tab'))).toEqual([])
})
