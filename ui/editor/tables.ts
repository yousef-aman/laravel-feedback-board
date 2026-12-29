import { DOMParser } from 'prosemirror-model'
import { schema } from './schema'

const HOLDS_MORE = 'ul, ol, pre, img, table, blockquote, p + p, div + div'

/** The words of a cell without the paragraph that some apps put around them. */
function moveInto(line: Element, from: Element): void {
    for (const child of Array.from(from.childNodes)) {
        if (child instanceof HTMLElement && child.matches('p, div, h1, h2, h3, h4, h5, h6')) moveInto(line, child)
        else line.append(child)
    }
}

/** A text has no tables here, so each row becomes a line: "Name | Age". */
function rowsToLines(root: ParentNode): void {
    // The inner tables come first, and a table with more than words in it is left to the parser.
    for (const table of Array.from(root.querySelectorAll('table')).reverse()) {
        if (table.querySelector(HOLDS_MORE) !== null) continue
        const lines = document.createElement('p')
        for (const row of table.querySelectorAll('tr')) {
            if (row.textContent.trim() === '') continue
            if (lines.childNodes.length > 0) lines.append(document.createElement('br'))
            Array.from(row.children).forEach((cell, index) => {
                if (index > 0) lines.append(' | ')
                moveInto(lines, cell)
            })
        }
        table.replaceWith(lines)
    }
}

class PastedParser extends DOMParser {
    override parseSlice(...[dom, options]: Parameters<DOMParser['parseSlice']>): ReturnType<DOMParser['parseSlice']> {
        rowsToLines(dom as Element)

        return super.parseSlice(dom, options)
    }
}

export const pastedParser = new PastedParser(schema, DOMParser.fromSchema(schema).rules)
