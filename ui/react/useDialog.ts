import { useContext, useEffect, useRef } from 'react'
import type { RefObject } from 'react'
import { RootContext } from './Surface'

const TABBABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), summary, [tabindex]:not([tabindex="-1"])'
/** What the Tab of Safari stops at by default; it passes over buttons, links, radios and file inputs. */
const FIELD = 'input:not([type="radio"], [type="checkbox"], [type="file"]), select, textarea, [tabindex="0"]'

interface Layer {
    root: Document | ShadowRoot
    panel: HTMLElement
    close: () => void
    /** What may get the focus back, the best one first. */
    openers: (HTMLElement | null)[]
    /** Where the person pressed last: with nothing focused, Tab goes on from there. Safari on macOS focuses no clicked button, link or radio. */
    pressed: Node | null
}

interface Dialogs {
    /** The open ones, the topmost last, whatever root each one is in. */
    layers: Layer[]
    handled: WeakSet<Event>
    unlockScroll: (() => void) | null
}

// The button's form, the ready screens and an app's own build each bring this file, and share one page.
const dialogs = ((globalThis as { feedbackBoardDialogs?: Dialogs }).feedbackBoardDialogs ??= { layers: [], handled: new WeakSet(), unlockScroll: null })
const { layers, handled } = dialogs

/** Without the buttons an arrow key reaches, and those in a closed `<details>`, where the browser can say so. A group of radios is one step, at the chosen one. */
function tabbables(panel: HTMLElement): HTMLElement[] {
    return Array.from(panel.querySelectorAll<HTMLElement>(TABBABLE)).filter((element) => element.tabIndex >= 0 && (element.checkVisibility?.() ?? true) && !element.matches('[type="radio"]:not(:checked)'))
}

/** Whether the element is in the topmost dialog. */
export function isOnTop(element: HTMLElement): boolean {
    return layers[layers.length - 1]?.panel.contains(element) ?? false
}

/** Whether the element took the focus: one that is gone, hidden or disabled does not. */
function takesFocus(element: HTMLElement | null): boolean {
    element?.focus()

    return element !== null && (element.getRootNode() as Document | ShadowRoot).activeElement === element
}

/** Where the focus is when a dialog opens. */
export function focusInto(panel: HTMLElement): void {
    const first = tabbables(panel)[0]
    if (first === undefined) panel.tabIndex = -1
    ;(first ?? panel).focus()
}

export function focusHeading(screen: HTMLElement | null | undefined): void {
    const heading = screen?.querySelector('h1') ?? document.querySelector('h1')
    if (heading === null) return
    heading.tabIndex = -1
    // It may be the heading of the page that the browser's Back has just brought, at the place where it was left.
    heading.focus({ preventScroll: true })
}

/** The panel with its backdrop. */
function show({ panel }: Layer, visible: boolean): void {
    const overlay = panel.closest<HTMLElement>('.fb-dialog, .fb-slide-over') ?? panel
    overlay.style.visibility = visible ? '' : 'hidden'
}

function lockScroll(): () => void {
    const { style, clientWidth } = document.documentElement
    const { overflow, paddingRight } = style
    const scrollbar = window.innerWidth - clientWidth
    style.overflow = 'hidden'
    if (scrollbar > 0) style.paddingRight = `${scrollbar}px`

    return () => {
        style.overflow = overflow
        style.paddingRight = paddingRight
        // An empty one is still a style that Livewire writes again on the way back, and that a content policy refuses.
        if (style.length === 0) document.documentElement.removeAttribute('style')
    }
}

/** Each dialog listens on its own root and on the page, because an element may keep keys inside its shadow root. */
function onKeyDown(event: Event): void {
    const top = layers[layers.length - 1]
    if (top === undefined || !(event instanceof KeyboardEvent) || handled.has(event)) return
    handled.add(event)

    if (event.key === 'Escape') {
        // It belongs to an input method: it drops the character that is being composed. Safari says so only by the code.
        if (event.isComposing || event.keyCode === 229) return
        // Else Safari leaves its full screen too.
        event.preventDefault()
        top.close()
        return
    }
    if (event.key !== 'Tab') return

    const items = tabbables(top.panel)
    const active = top.root.activeElement
    const from = [active, top.pressed].find((node) => node !== null && node !== top.panel && top.panel.contains(node))
    const way = event.shiftKey ? Node.DOCUMENT_POSITION_PRECEDING : Node.DOCUMENT_POSITION_FOLLOWING
    const ahead = from ? items.filter((item) => (from.compareDocumentPosition(item) & way) !== 0) : []
    // The browser's own step stays inside: it finds a field before the end.
    if (from === active && ahead.some((item) => item.matches(FIELD))) return
    event.preventDefault()
    const rest = ahead.length > 0 ? ahead : items
    rest[event.shiftKey ? rest.length - 1 : 0]?.focus()
}

/** The focus moves into the panel and stays there, Escape closes the topmost dialog, the page behind does not scroll. */
export function useDialog(open: boolean, close: () => void, panel: RefObject<HTMLElement | null>, opener?: RefObject<HTMLElement | null>): void {
    const screen = useContext(RootContext)
    const latestClose = useRef(close)
    useEffect(() => {
        latestClose.current = close
    })

    useEffect(() => {
        const element = panel.current
        if (!open || element === null) return undefined

        const root = element.getRootNode() as Document | ShadowRoot
        // Not the active element: Safari and Firefox on macOS do not focus a clicked button.
        const from = opener?.current ?? null
        const layer: Layer = { root, panel: element, close: () => latestClose.current(), openers: [from], pressed: null }
        dialogs.unlockScroll ??= lockScroll()
        if (from === null && layers.some((one) => one.panel.isConnected)) {
            // Nobody pressed anything for it just now. It took a while to load, and waits until what was opened meanwhile is closed.
            layers.unshift(layer)
            show(layer, false)
        } else {
            layers.push(layer)
            if (!element.contains(root.activeElement)) focusInto(element)
        }

        const listen = (event: Event) => onKeyDown(event)
        const press = (event: Event) => {
            layer.pressed = event.composedPath()[0] as Node
        }
        element.addEventListener('pointerdown', press, true)
        root.addEventListener('keydown', listen)
        document.addEventListener('keydown', listen)

        return () => {
            element.removeEventListener('pointerdown', press, true)
            root.removeEventListener('keydown', listen)
            document.removeEventListener('keydown', listen)
            const index = layers.indexOf(layer)
            layers.splice(index, 1)
            if (layers.length === 0) {
                dialogs.unlockScroll?.()
                dialogs.unlockScroll = null
            }

            // A dialog above this one keeps the focus, and gives it back to this one's opener later.
            const above = layers[index]
            if (above !== undefined) {
                above.openers.push(...layer.openers)
                return
            }
            const below = layers[layers.length - 1]
            if (below !== undefined) {
                show(below, true)
                if (!layer.openers.some((one) => below.panel.contains(one) && takesFocus(one))) focusInto(below.panel)
                return
            }
            if (layer.openers.some(takesFocus)) return
            if (document.activeElement !== null && document.activeElement !== document.body) return
            focusHeading(screen?.current)
        }
    }, [open, panel, opener, screen])
}
