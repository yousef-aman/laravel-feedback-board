import { describe, expect, it } from 'vitest'
import { checkFile, fill, humanSize, isImage, namePasted, pastedFiles } from '../../../ui/core/files'

const strings = { size_kb: ':size KB', size_mb: ':size MB' }
const limits = { max_kb: 2048, extensions: ['jpg', 'png'] }
const now = new Date(2026, 11, 20, 4, 5, 6)

function fileOf(name: string, type = '', bytes = 1): File {
    return new File([new Uint8Array(bytes)], name, { type })
}

function clipboard(parts: { files?: File[]; items?: File[]; text?: string }): DataTransfer {
    return {
        files: parts.files ?? [],
        items: (parts.items ?? []).map((file) => ({ kind: 'file', getAsFile: () => file })),
        getData: (type: string) => (type === 'text/plain' ? (parts.text ?? '') : ''),
    } as unknown as DataTransfer
}

describe('files', () => {
    it('fills placeholders in one pass', () => {
        expect(fill(':name is larger than :size MB.', { name: ':size.png', size: 2 })).toBe(':size.png is larger than 2 MB.')
    })

    it('accepts an allowed extension in any case', () => {
        expect(checkFile(fileOf('PHOTO.JPG'), limits)).toBeNull()
    })

    it('refuses a name with no extension, and a wrong one', () => {
        expect(checkFile(fileOf('README'), limits)).toBe('type')
        expect(checkFile(fileOf('a.exe'), limits)).toBe('type')
    })

    it('refuses a file over max_kb', () => {
        expect(checkFile(fileOf('a.png', '', 2049 * 1024), limits)).toBe('too_large')
        expect(checkFile(fileOf('a.png', '', 2048 * 1024), limits)).toBeNull()
    })

    it('formats sizes like the server', () => {
        expect(humanSize(245760, strings)).toBe('240 KB')
        expect(humanSize(1572864, strings)).toBe('1.5 MB')
        expect(humanSize(10, strings)).toBe('1 KB')
        expect(humanSize(10485760, strings)).toBe('10 MB')
    })

    it('does not match placeholder names found on the prototype', () => {
        expect(fill(':constructor :name', { name: 'x' })).toBe(':constructor x')
    })

    it('recognises the four image types', () => {
        expect(isImage(fileOf('a.png', 'image/png'))).toBe(true)
        expect(isImage(fileOf('a.svg', 'image/svg+xml'))).toBe(false)
    })

    it('renames generic pasted images', () => {
        const [file] = namePasted([fileOf('image.png', 'image/png')], now)

        expect(file?.name).toBe('screenshot-20261220-040506.png')
        expect(file?.type).toBe('image/png')
    })

    it('numbers several images of one paste', () => {
        const names = namePasted([fileOf('image.png', 'image/png'), fileOf('image.png', 'image/png'), fileOf('image.png', 'image/png')], now).map((file) => file.name)

        expect(names).toEqual(['screenshot-20261220-040506.png', 'screenshot-20261220-040506-2.png', 'screenshot-20261220-040506-3.png'])
    })

    it('numbers by the full name, so a png and a jpeg of one paste do not collide', () => {
        const names = namePasted([fileOf('image.png', 'image/png'), fileOf('image.jpg', 'image/jpeg')], now).map((file) => file.name)

        expect(names).toEqual(['screenshot-20261220-040506.png', 'screenshot-20261220-040506.jpg'])
    })

    it('keeps the name of a pasted file that has one', () => {
        const diagram = fileOf('diagram.png', 'image/png')
        const pdf = fileOf('image.png', 'application/pdf')

        const [first, second] = namePasted([diagram, pdf], now)

        expect(first).toBe(diagram)
        expect(second).toBe(pdf)
        expect(second?.name).toBe('image.png')
        expect(second?.type).toBe('application/pdf')
    })

    it('lets text win in a text field', () => {
        const input = document.createElement('input')
        const data = clipboard({ files: [fileOf('image.png', 'image/png')], text: 'x' })

        expect(pastedFiles(data, input, now)).toBeNull()
        expect(pastedFiles(data, document.createElement('div'), now)).toHaveLength(1)
    })

    it('takes files from clipboard items when files is empty', () => {
        const result = pastedFiles(clipboard({ items: [fileOf('image.png', 'image/png')] }), null, now)

        expect(result?.map((file) => file.name)).toEqual(['screenshot-20261220-040506.png'])
    })

    it('lets a paste without files go through', () => {
        expect(pastedFiles(clipboard({ text: 'hello' }), null, now)).toBeNull()
        expect(pastedFiles(null, null, now)).toBeNull()
    })
})
