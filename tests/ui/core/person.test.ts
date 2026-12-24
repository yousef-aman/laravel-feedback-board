import { describe, expect, it } from 'vitest'
import people from '../../contract/people.json'
import { personHue, personInitial } from '../../../ui/core/person'

describe('a person', () => {
    it.each(people)('$name has the initial and the hue the server gives', ({ name, initial, hue }) => {
        expect(personInitial(name)).toBe(initial)
        expect(personHue(name)).toBe(hue)
    })
})
