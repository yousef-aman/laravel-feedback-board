import { describe, expect, it } from 'vitest'
import { renderToStaticMarkup } from 'react-dom/server'

describe('jsx', () => {
    it('compiles with the automatic runtime and no React import', () => {
        expect(renderToStaticMarkup(<p className="fb-x">hi</p>)).toBe('<p class="fb-x">hi</p>')
    })
})
