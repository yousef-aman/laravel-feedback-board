import { baseKeymap, chainCommands, exitCode, setBlockType, splitBlock, toggleMark } from 'prosemirror-commands'
import { redo, undo } from 'prosemirror-history'
import { InputRule, inputRules, textblockTypeInputRule, undoInputRule, wrappingInputRule } from 'prosemirror-inputrules'
import type { MarkType, NodeType, ResolvedPos } from 'prosemirror-model'
import { liftListItem, sinkListItem, splitListItem, wrapInList } from 'prosemirror-schema-list'
import { TextSelection } from 'prosemirror-state'
import type { Command, EditorState, Plugin, Transaction } from 'prosemirror-state'
import type { PlacedImage } from '../core/editor'
import { schema } from './schema'

const { nodes, marks } = schema

/** The level of the headings the button makes: the texts stand below the headings of a page. */
const LEVEL = 3

export const bold = toggleMark(marks.strong)
export const italic = toggleMark(marks.em)

export function hasMark({ selection, storedMarks, doc }: EditorState, type: MarkType): boolean {
    const { empty, $from, ranges } = selection
    if (empty) return type.isInSet(storedMarks ?? $from.marks()) !== undefined

    return ranges.some((range) => doc.rangeHasMark(range.$from.pos, range.$to.pos, type))
}

/** The innermost list around the selection. */
export function listAround({ selection: { $from } }: EditorState): { type: NodeType; pos: number } | null {
    for (let depth = $from.depth; depth > 0; depth--) {
        const { type } = $from.node(depth)
        if (type === nodes.bullet_list || type === nodes.ordered_list) return { type, pos: $from.before(depth) }
    }

    return null
}

export function inHeading({ selection: { $from } }: EditorState): boolean {
    return $from.parent.type === nodes.heading
}

export const heading: Command = (state, dispatch) => (inHeading(state) ? setBlockType(nodes.paragraph) : setBlockType(nodes.heading, { level: LEVEL }))(state, dispatch)

/** Makes a list, turns it into the other kind, or takes the lines out of it. */
export function toggleList(type: NodeType): Command {
    return (state, dispatch) => {
        const around = listAround(state)
        if (around?.type === type) return liftListItem(nodes.list_item)(state, dispatch)
        if (around !== null) {
            dispatch?.(state.tr.setNodeMarkup(around.pos, type))

            return true
        }
        if (wrapInList(type)(state, dispatch)) return true

        // An item starts with a plain line, so a heading becomes one first.
        let plain: Transaction | undefined
        setBlockType(nodes.paragraph)(state, (tr) => (plain = tr))
        if (plain === undefined) return false
        const tr = plain

        return wrapInList(type)(
            state.apply(tr),
            dispatch &&
                ((wrap) => {
                    for (const step of wrap.steps) tr.step(step)
                    dispatch(tr.scrollIntoView())
                }),
        )
    }
}

/** The link around the selection, as far as it reaches. */
export function linkAround({ selection: { $from, $to } }: EditorState): { from: number; to: number; href: string } | null {
    const markAt = ($pos: ResolvedPos) => marks.link.isInSet($pos.nodeAfter?.marks ?? []) ?? marks.link.isInSet($pos.nodeBefore?.marks ?? [])
    const link = markAt($from)
    if (link === undefined || !$from.sameParent($to)) return null

    const runs: { from: number; to: number }[] = []
    $from.parent.forEach((node, offset) => {
        if (!link.isInSet(node.marks)) return
        const from = $from.start() + offset
        const last = runs[runs.length - 1]
        if (last?.to === from) last.to += node.nodeSize
        else runs.push({ from, to: from + node.nodeSize })
    })
    const run = runs.find(({ from, to }) => from <= $from.pos && to >= $to.pos)

    return run === undefined ? null : { ...run, href: String(link.attrs['href']) }
}

/** Puts a link on what is selected, or the address itself where nothing is. */
export function setLink(href: string): Command {
    return (state, dispatch) => {
        const mark = marks.link.create({ href })
        const around = linkAround(state)
        const { from, to, empty, $from } = state.selection
        const range = around ?? { from, to }
        if (!$from.parent.type.allowsMarkType(marks.link)) return false

        const { tr } = state
        if (around === null && empty) tr.replaceSelectionWith(schema.text(href.replace(/^mailto:/, ''), [mark, ...$from.marks()]), false)
        else tr.removeMark(range.from, range.to, marks.link).addMark(range.from, range.to, mark)
        dispatch?.(tr.scrollIntoView())

        return true
    }
}

export const unlink: Command = (state, dispatch) => {
    const around = linkAround(state)
    if (around === null) return false
    dispatch?.(state.tr.removeMark(around.from, around.to, marks.link))

    return true
}

/** The end of the step before, for a cursor in a new and empty one: a picture there shows what was just written. */
function stepBefore($pos: ResolvedPos): number | null {
    const item = $pos.depth > 1 ? $pos.node(-1) : null
    if (item?.type !== nodes.list_item || item.childCount > 1 || $pos.parent.content.size > 0) return null
    const before = $pos.node(-2).maybeChild($pos.index(-2) - 1)

    return before?.lastChild?.isTextblock === true && before.lastChild.content.size > 0 ? $pos.before(-1) - 1 : null
}

/** Puts images between the lines, at the selection or at a place, and the cursor on the line below them. */
export function placeImages(images: readonly PlacedImage[], at?: number): Command {
    return (state, dispatch) => {
        if (images.length === 0) return false
        const { tr } = state
        if (at !== undefined) tr.setSelection(TextSelection.near(tr.doc.resolve(at)))
        else if (state.selection instanceof TextSelection) tr.deleteSelection()

        let pos = tr.selection.to
        const $pos = tr.doc.resolve(pos)
        const step = stepBefore($pos)
        if (step !== null) {
            const placed = images.map(({ key, name }) => nodes.image.create({ key, name }))
            dispatch?.(tr.insert(step, placed).scrollIntoView())

            return true
        }
        if ($pos.parent.isTextblock) {
            const atStart = $pos.parentOffset === 0
            const atEnd = $pos.parentOffset === $pos.parent.content.size
            const index = $pos.index(-1)
            if ($pos.parent.type === nodes.code_block) pos = $pos.after()
            else if (!atStart && !atEnd) {
                tr.split(pos)
                pos += 1
            } else pos = atStart && $pos.node(-1).canReplaceWith(index, index, nodes.image) ? $pos.before() : $pos.after()
        }
        for (const { key, name } of images) {
            tr.insert(pos, nodes.image.create({ key, name }))
            pos += 1
        }
        if (tr.doc.resolve(pos).nodeAfter?.isTextblock !== true) tr.insert(pos, nodes.paragraph.create())
        dispatch?.(tr.setSelection(TextSelection.create(tr.doc, pos + 1)).scrollIntoView())

        return true
    }
}

const lineBreak: Command = (state, dispatch) => {
    const { $from } = state.selection
    if (!$from.parent.canReplaceWith($from.index(), $from.index(), nodes.hard_break)) return false
    dispatch?.(state.tr.replaceSelectionWith(nodes.hard_break.create()).scrollIntoView())

    return true
}

/** Below an image in a list, an empty line and Enter start the next item: a person writing steps does not mean to leave the list. */
const nextItem: Command = (state, dispatch) => {
    const { $from, empty } = state.selection
    const item = $from.depth > 1 ? $from.node(-1) : null
    if (!empty || item?.type !== nodes.list_item || $from.parent.content.size > 0) return false
    const index = $from.index(-1)
    if (index !== item.childCount - 1 || index === 0 || item.child(index - 1).type !== nodes.image) return false

    const { tr } = state
    tr.delete($from.before(), $from.after())
    const after = tr.mapping.map($from.after(-1))
    tr.insert(after, nodes.list_item.create(null, nodes.paragraph.create()))
    dispatch?.(tr.setSelection(TextSelection.create(tr.doc, after + 2)).scrollIntoView())

    return true
}

/** The keys of the text. Tab is not among them: it leaves the field, as in every other one. */
export function keys(link: Command): Record<string, Command> {
    return {
        ...baseKeymap,
        'Mod-b': bold,
        'Mod-i': italic,
        'Mod-k': link,
        'Mod-z': undo,
        'Shift-Mod-z': redo,
        'Mod-y': redo,
        'Mod-]': sinkListItem(nodes.list_item),
        'Mod-[': liftListItem(nodes.list_item),
        'Enter': chainCommands(nextItem, splitListItem(nodes.list_item), baseKeymap['Enter'] as Command),
        'Shift-Enter': chainCommands(exitCode, lineBreak, splitBlock),
        'Backspace': chainCommands(undoInputRule, baseKeymap['Backspace'] as Command),
    }
}

/** `**bold**` becomes bold as its last sign is typed. */
function marking(sign: string, type: MarkType): InputRule {
    const one = sign.replace(/[*]/g, '\\$&')
    const letter = `[^\\s${one.slice(-2)}]`
    const expression = new RegExp(`(?<=^|[\\s(])${one}(${letter}(?:[^${one.slice(-2)}]*${letter})?)${one}$`, 'u')

    return new InputRule(
        expression,
        ({ tr }, [, inner = ''], start, end) => {
            const from = start + sign.length

            return tr
                .delete(from + inner.length, end)
                .delete(start, from)
                .addMark(start, start + inner.length, type.create())
                .removeStoredMark(type)
        },
        { inCodeMark: false },
    )
}

/** The value of digits of any script that people number steps with. */
function count(digits: string): number {
    return Number(digits.replace(/[٠-٩]/g, (digit) => String(digit.charCodeAt(0) - 0x660)).replace(/[۰-۹]/g, (digit) => String(digit.charCodeAt(0) - 0x6f0)))
}

export function shortcuts(): Plugin {
    return inputRules({
        rules: [
            wrappingInputRule(
                /^\s*([\d٠-٩۰-۹]{1,3})[.)-]\s$/,
                nodes.ordered_list,
                ([, digits = '1']) => ({ start: count(digits) }),
                ([, digits = '1'], list) => list.childCount + (list.attrs['start'] as number) === count(digits),
            ),
            wrappingInputRule(/^\s*[-*+•]\s$/, nodes.bullet_list),
            wrappingInputRule(/^\s*>\s$/, nodes.blockquote),
            textblockTypeInputRule(/^(#{1,6})\s$/, nodes.heading, ([, signs = '']) => ({ level: signs.length })),
            textblockTypeInputRule(/^```$/, nodes.code_block),
            marking('**', marks.strong),
            marking('*', marks.em),
            marking('~~', marks.strike),
            marking('`', marks.code),
        ],
    })
}
