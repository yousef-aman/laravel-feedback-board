import { cleanup, createEvent, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, describe, expect, it } from 'vitest'
import type { Attachment } from '../../../../ui/core'
import { filesBeside, imageKey, imageUrls } from '../../../../ui/core'
import { LightboxProvider } from '../../../../ui/react/parts/Lightbox'
import { Text } from '../../../../ui/react/parts/Text'
import { InScreen, reportsScreenConfig } from '../helpers'

const file = (id: number, key: string | null, image = true): Attachment => ({ id, name: `${id}.png`, url: `https://app.test/files/${id}`, image, size: 1, key, created_at: null })

afterEach(cleanup)

describe('the images of a text', () => {
    it('are the ones of its own files, by their keys', () => {
        const files = [file(1, null), file(2, 'abcd1234'), file(3, 'abcd1234'), file(4, 'log12345', false)]

        expect([...imageUrls(files)]).toEqual([['abcd1234', 'https://app.test/files/2']])
        expect(['image:abcd1234', 'image:ABCD1234', 'image:abc', 'https://a.b/image:abcd1234'].map(imageKey)).toEqual(['abcd1234', null, null, null])
    })

    it('are not shown again beside it', () => {
        const files = [file(1, null), file(2, 'abcd1234'), file(3, 'gone1234'), file(4, 'log12345', false)]
        const text = '![a](image:abcd1234) [log](image:log12345)'

        expect(filesBeside(files, text, 'markdown').map(({ id }) => id)).toEqual([1, 3, 4])
        expect(filesBeside(files, text, 'plain')).toBe(files)
        expect(filesBeside(files, null, 'markdown')).toBe(files)
    })

    it('open in full size, and in a new tab with a click that asks for one', () => {
        render(
            <InScreen config={reportsScreenConfig()}>
                <LightboxProvider>
                    <Text text="Look: ![a.png](image:abcd1234)" format="markdown" files={[file(2, 'abcd1234')]} />
                </LightboxProvider>
            </InScreen>,
        )
        const picture = screen.getByAltText('a.png')

        const withKey = createEvent.click(picture, { ctrlKey: true })
        fireEvent(picture, withKey)
        expect(withKey.defaultPrevented).toBe(false)
        expect(screen.queryByRole('dialog')).toBeNull()

        const plain = createEvent.click(picture)
        fireEvent(picture, plain)
        expect(plain.defaultPrevented).toBe(true)
        expect(screen.getByRole('dialog').querySelector('.fb-lightbox__img')?.getAttribute('src')).toBe('https://app.test/files/2')
        expect(screen.getByRole('dialog').querySelector('.fb-lightbox__name')?.textContent).toBe('a.png')
    })
})
