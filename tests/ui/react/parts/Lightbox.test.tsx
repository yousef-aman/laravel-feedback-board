import { cleanup, fireEvent, render, screen, within } from '@testing-library/react'
import { useState } from 'react'
import { renderToStaticMarkup } from 'react-dom/server'
import { afterEach, expect, it } from 'vitest'
import { Drawer } from '../../../../ui/react/parts/Drawer'
import { LightboxProvider, Thumb } from '../../../../ui/react/parts/Lightbox'
import { InScreen, shadowPlace } from '../helpers'

afterEach(cleanup)

const picture = { name: 'صورة <b>.png', url: 'https://app.test/feedback-board/attachments/1' }

it('draws a thumb with a name for a screen reader', () => {
    render(
        <InScreen>
            <LightboxProvider>
                <Thumb attachment={picture} />
            </LightboxProvider>
        </InScreen>,
    )
    const thumb = screen.getByRole('button', { name: `Enlarge ${picture.name}` })
    expect(thumb.className).toBe('fb-thumb')
    const image = thumb.querySelector('img')
    expect(Object.fromEntries(Array.from(image?.attributes ?? []).map(({ name, value }) => [name, value]))).toEqual({
        src: picture.url,
        alt: '',
        loading: 'lazy',
        decoding: 'async',
    })
})

it('says that a thumb may load late before it says from where', () => {
    // React 18 sets the attributes in the order written here; in the browser React 19 sets the address last by itself.
    const markup = renderToStaticMarkup(
        <InScreen>
            <Thumb attachment={picture} />
        </InScreen>,
    )
    expect(markup).toContain('<img loading="lazy" decoding="async" src="')
})

function Screen() {
    const [open, setOpen] = useState(true)

    return (
        <LightboxProvider>
            <Drawer open={open} onClose={() => setOpen(false)} labelledBy="x" wide>
                <button type="button">Close the drawer</button>
                <Thumb attachment={picture} />
            </Drawer>
        </LightboxProvider>
    )
}

it('shows the picture over the drawer, and goes back to the thumb', () => {
    const { place, root } = shadowPlace()
    render(
        <InScreen overlay={place}>
            <Screen />
        </InScreen>,
    )
    const thumb = within(place).getByRole('button', { name: /^Enlarge/ })
    const lightbox = () => within(place).queryByRole('dialog', { name: 'Image preview' })
    const enlarge = () => {
        fireEvent.click(thumb)
        const shown = lightbox()
        if (shown === null) throw new Error('No lightbox.')

        return shown
    }

    const box = enlarge()
    expect(box.className).toBe('fb-lightbox')
    expect(box.getAttribute('aria-modal')).toBe('true')
    expect(box.querySelector('.fb-lightbox__name')?.textContent).toBe(picture.name)
    expect(box.querySelector('.fb-lightbox__name')?.getAttribute('dir')).toBe('auto')
    expect(box.querySelector('img')?.getAttribute('src')).toBe(picture.url)
    const download = within(box).getByRole('link', { name: 'Download' })
    expect(download.getAttribute('href')).toBe(picture.url)
    expect(download.hasAttribute('download')).toBe(true)
    expect(root.activeElement).toBe(within(box).getByRole('button', { name: 'Close the preview' }))

    fireEvent.keyDown(root.activeElement as Element, { key: 'Escape' })
    expect(lightbox()).toBeNull()
    expect(place.querySelector('.fb-slide-over')).not.toBeNull()
    expect(root.activeElement).toBe(thumb)

    fireEvent.click(enlarge().querySelector('img') as Element)
    expect(lightbox()).not.toBeNull()
    fireEvent.click(lightbox() as Element)
    expect(lightbox()).toBeNull()

    fireEvent.click(within(enlarge()).getByRole('button', { name: 'Close the preview' }))
    expect(lightbox()).toBeNull()
    fireEvent.keyDown(thumb, { key: 'Escape' })
    expect(place.querySelector('.fb-slide-over')).toBeNull()
})
