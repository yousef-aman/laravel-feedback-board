import { act } from '@testing-library/react'
import type { ReportSheetProps } from '../../../ui/react/ReportSheet'

export interface FormFile {
    /** The addresses it was loaded from. */
    loads: string[]
    down: boolean
    mountForm: (place: HTMLElement) => { render: (props: ReportSheetProps) => void; unmount: () => void }
}

const NAMES = ['feedback-board-button', 'feedback-board-reports', 'feedback-board-kanban', 'feedback-board-dialogs']
let files = 0

/** An address for `data-form` whose file does what `file` says. The comment at its end takes what is added to the address. */
export function serveForm(file: FormFile): string {
    Object.assign(globalThis, { formFile: file })
    const code = `const file = globalThis.formFile; file.loads.push(import.meta.url); if (file.down) throw new Error('down'); export const mountForm = (place) => file.mountForm(place) //${files++}`

    return `data:text/javascript,${encodeURIComponent(code)}`
}

/** A form that only remembers what it was asked to show. */
export function standInForm(): FormFile & { places: HTMLElement[]; shown: ReportSheetProps[]; unmounted: number } {
    const file = {
        loads: [] as string[],
        down: false,
        places: [] as HTMLElement[],
        shown: [] as ReportSheetProps[],
        unmounted: 0,
        mountForm: (place: HTMLElement) => {
            file.places.push(place)

            return {
                render: (props: ReportSheetProps) => {
                    file.shown.push(props)
                    place.innerHTML = props.open ? '<div role="dialog"></div>' : ''
                },
                unmount: () => {
                    file.unmounted++
                    place.innerHTML = ''
                },
            }
        },
    }

    return file
}

export function printed(config: unknown): string {
    return `<script type="application/json">${typeof config === 'string' ? config : JSON.stringify(config)}</script>`
}

/** Puts an element in the page as the server prints it. */
export function put(name: string, content: string, attributes: Record<string, string> = {}, parent: Element = document.body): HTMLElement {
    const place = document.createElement('div')
    place.innerHTML = `<${name} class="fb-scope">${content}</${name}>`
    const element = place.firstElementChild as HTMLElement
    for (const [attribute, value] of Object.entries(attributes)) element.setAttribute(attribute, value)
    parent.append(element)

    return element
}

export function rootOf(element: Element | null): ShadowRoot {
    if (element === null || element.shadowRoot === null) throw new Error('There is no shadow root.')

    return element.shadowRoot
}

export function links(root: ShadowRoot): HTMLLinkElement[] {
    return Array.from(root.querySelectorAll('link'))
}

export function dialogHosts(): HTMLElement[] {
    return Array.from(document.querySelectorAll<HTMLElement>('feedback-board-dialogs'))
}

/** jsdom loads no stylesheets: every link that waits is told that its file is there. */
export function loadStylesheets(event: 'load' | 'error' = 'load'): void {
    act(() => {
        for (const element of Array.from(document.querySelectorAll(NAMES.join()))) {
            for (const link of links(rootOf(element))) if (link.getAttribute('data-fb-stylesheet') === '') link.dispatchEvent(new Event(event))
        }
    })
}

/** Lets observers and timers that are due have their turn. */
export async function settled(): Promise<void> {
    await act(() => new Promise<void>((resolve) => setTimeout(resolve)))
}

export function visible(element: HTMLElement): boolean {
    return rootOf(element).querySelector<HTMLElement>('.fb-root')?.hidden === false
}
