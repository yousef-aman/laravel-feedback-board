import { cleanup, fireEvent, render, screen } from '@testing-library/react'
import type { ReactElement } from 'react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { ReportApiError } from '../../../../ui/core/client'
import { ICONS } from '../../../../ui/core/icons'
import { Appbar } from '../../../../ui/react/parts/Appbar'
import { Avatar } from '../../../../ui/react/parts/Avatar'
import { CommentBody } from '../../../../ui/react/parts/CommentBody'
import { Files } from '../../../../ui/react/parts/Files'
import { LoadFailed } from '../../../../ui/react/parts/LoadFailed'
import { RelativeTime } from '../../../../ui/react/parts/RelativeTime'
import { StatusBadge } from '../../../../ui/react/parts/StatusBadge'
import { TypeIcon } from '../../../../ui/react/parts/TypeIcon'
import { InScreen, reportsScreenConfig } from '../helpers'

afterEach(() => {
    cleanup()
    vi.useRealTimers()
})

/** What the part draws, with each icon's drawing cut to its name. */
function html(part: ReactElement): string {
    const { container } = render(<InScreen>{part}</InScreen>)
    for (const icon of container.querySelectorAll('svg')) {
        const path = icon.querySelector('path')?.getAttribute('d')
        icon.replaceWith(`[${Object.entries(ICONS).find(([, drawing]) => drawing === path)?.[0]}]`)
    }

    return container.firstElementChild?.innerHTML ?? ''
}

describe('Avatar', () => {
    it('shows the initial in the colour of the name', () => {
        expect(html(<Avatar name="Sara Ali" />)).toMatch(/^<span class="fb-avatar fb-avatar--\d" aria-hidden="true">S<\/span>$/)
        expect(html(<Avatar name="Sara Ali" size="lg" />)).toMatch(/^<span class="fb-avatar fb-avatar--\d fb-avatar--lg" aria-hidden="true">S<\/span>$/)
    })

    it('has a mark for a person without a name', () => {
        const unknown = html(<Avatar name={null} />)
        expect(unknown).toContain('>?<')
        expect(html(<Avatar name="  " />)).toBe(unknown)
    })
})

it('draws the icon of each type', () => {
    expect(html(<TypeIcon type="bug" />)).toBe('<span class="fb-type-icon fb-type-icon--bug" aria-hidden="true">[exclamation-triangle]</span>')
    expect(html(<TypeIcon type="feature" size="sm" />)).toBe('<span class="fb-type-icon fb-type-icon--feature fb-type-icon--sm" aria-hidden="true">[light-bulb]</span>')
    expect(html(<TypeIcon type="question" />)).toContain('[question-mark-circle]')
    expect(html(<TypeIcon type="other" />)).toContain('[ellipsis-horizontal-circle]')
})

it.each([
    ['new', 'gray', 'New'],
    ['in_review', 'info', 'In review'],
    ['in_progress', 'warning', 'In progress'],
    ['resolved', 'success', 'Resolved'],
    ['closed', 'gray', 'Closed'],
    ['declined', 'danger', 'Declined'],
] as const)('names the status %s', (status, color, name) => {
    expect(html(<StatusBadge status={status} />)).toBe(`<span class="fb-badge fb-badge--${color}">${name}</span>`)
})

it('says how long ago', () => {
    vi.useFakeTimers({ now: new Date('2026-06-10T10:00:00Z') })
    expect(html(<RelativeTime iso="2026-06-08T09:12:00+00:00" className="when" title="8 June" />)).toBe(
        '<time class="when" datetime="2026-06-08T09:12:00+00:00" title="8 June">2 days ago</time>',
    )
    expect(html(<RelativeTime iso={null} />)).toBe('')
})

describe('CommentBody', () => {
    const body = '**Fixed** <b>it</b>'

    it('reads Markdown only from an AI author', () => {
        expect(html(<CommentBody comment={{ role: 'ai', body }} />)).toBe('<div class="fb-md"><p dir="auto"><strong>Fixed</strong> &lt;b&gt;it&lt;/b&gt;</p></div>')
        for (const role of ['reporter', 'developer'] as const) {
            expect(html(<CommentBody comment={{ role, body }} />)).toBe('<p class="fb-prose" dir="auto">**Fixed** &lt;b&gt;it&lt;/b&gt;</p>')
        }
    })
})

it('shows the images as thumbs and lists the other files', () => {
    const file = (id: number, name: string, image: boolean) => ({ id, name, url: `https://app.test/files/${id}`, image, size: 1, created_at: null })
    const link = (id: number, name: string) => `<li><a class="fb-doc-link" href="https://app.test/files/${id}">[paper-clip]<span dir="auto">${name}</span></a></li>`
    const drawn = html(<Files files={[file(1, 'سجل.txt', false), file(2, 'a.png', true), file(3, 'b.pdf', false), file(4, 'c.png', true)]} />)
    expect(drawn.replace(/<img[^>]*>/g, '')).toBe(
        '<div class="fb-thumbs">' +
            ['a.png', 'c.png'].map((name) => `<button type="button" class="fb-thumb"><span class="fb-sr-only">Enlarge ${name}</span></button>`).join('') +
            `</div><ul class="fb-doc-links">${link(1, 'سجل.txt')}${link(3, 'b.pdf')}</ul>`,
    )
    expect(html(<Files files={[file(1, 'a.txt', false)]} />)).toBe(`<ul class="fb-doc-links">${link(1, 'a.txt')}</ul>`)
    expect(html(<Files files={[]} />)).toBe('')
})

it('says what failed and tries again', () => {
    const retry = vi.fn()
    render(
        <>
            <h1>Page</h1>
            <InScreen>
                <h1>Screen</h1>
                <LoadFailed error={new ReportApiError('Lost', 0)} onRetry={retry} />
            </InScreen>
        </>,
    )
    expect(screen.getByRole('alert').textContent).toContain('This could not be loaded.')
    fireEvent.click(screen.getByRole('button', { name: 'Try again' }))
    expect(retry).toHaveBeenCalledTimes(1)
    expect(document.activeElement?.textContent).toBe('Screen')
})

it('draws the bar of a standalone page', () => {
    const { app } = reportsScreenConfig()
    const inner = `<div class="fb-appbar__inner"><span class="fb-appbar__name" dir="auto">${app.name}</span><a class="fb-appbar__back" href="${app.url}">[home]Back to the app</a></div>`
    expect(html(<Appbar />)).toBe(`<header class="fb-appbar">${inner}</header>`)
    expect(html(<Appbar wide />)).toBe(`<header class="fb-appbar fb-appbar--wide">${inner}</header>`)
})
