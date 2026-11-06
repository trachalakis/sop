import { describe, it, expect, vi, afterEach } from 'vitest'
import { menuFixture } from './fixtures.js'
import {
  MENU_QUERY, fetchMenu, nameOf, optionGroupsOf, requiredMissing, toggleChoice, extrasOf, linePrice, lineTotal, cartTotal,
  addToCart, stepLine, createBody, printEntriesOf, EXTRAS_GROUP_KEY,
} from './menu.js'

const items = Object.fromEntries(menuFixture().flatMap((s) => s.items).map((i) => [i.id, i]))
const gyros = items[10]
const souvlaki = items[11]
const fish = items[12]

describe('menu: option groups', () => {
  it("an item's real groups come back as they are, with the rules", () => {
    const groups = optionGroupsOf(gyros)
    expect(groups.map((g) => [g.key, g.title, g.required, g.max])).toEqual([['100', 'Ψωμί', true, 1], ['101', 'Σάλτσες', false, 2]])
    expect(groups[0].choices).toEqual([{ id: '1001', name: 'Πίτα', price: 0 }, { id: '1002', name: 'Ψωμάκι', price: 0.5 }])
  })

  it('an item with only allExtras falls back to ONE optional group of them, uncapped', () => {
    const groups = optionGroupsOf(souvlaki)
    expect(groups).toHaveLength(1)
    expect(groups[0]).toMatchObject({ key: EXTRAS_GROUP_KEY, required: false, max: 2 })
    expect(groups[0].choices.map((c) => c.name)).toEqual(['Έξτρα κρέας', 'Χωρίς πίτα'])
    expect(requiredMissing(souvlaki, {})).toEqual([])
  })

  it('an item with no options at all has no groups', () => {
    expect(optionGroupsOf(items[20])).toEqual([])
  })

  it('an extra that sits in no real group is offered in a trailing optional group, one already grouped is not repeated', () => {
    const item = { ...gyros, extras: [...gyros.extras, { id: 9, name: 'Λεμόνι', price: 0 }] }
    const groups = optionGroupsOf(item)
    expect(groups.map((g) => g.key)).toEqual(['100', '101', EXTRAS_GROUP_KEY])
    expect(groups[2].choices.map((c) => c.name)).toEqual(['Λεμόνι'])
  })

  it('requiredMissing names the required groups with no choice', () => {
    expect(requiredMissing(gyros, {})).toEqual(['Ψωμί'])
    expect(requiredMissing(gyros, { 100: ['1001'] })).toEqual([])
  })

  it('a one-choice group swaps the choice; a capped group refuses past its cap', () => {
    const [bread, sauces] = optionGroupsOf(gyros)
    let sel = toggleChoice(bread, {}, 1001)
    sel = toggleChoice(bread, sel, 1002)
    expect(sel).toEqual({ 100: ['1002'] })
    sel = toggleChoice(sauces, sel, 1011)
    sel = toggleChoice(sauces, sel, 1012)
    const refused = toggleChoice(sauces, sel, 1013)
    expect(refused).toBe(sel)
    expect(toggleChoice(sauces, sel, 1011)[101]).toEqual(['1012'])
  })

  it('extrasOf flattens the chosen options to name + price, in group order', () => {
    expect(extrasOf(gyros, { 101: ['1013', '1011'], 100: ['1002'] })).toEqual([
      { name: 'Ψωμάκι', price: 0.5 }, { name: 'Τζατζίκι', price: 0.3 }, { name: 'Καυτερή', price: 0.2 },
    ])
  })
})

describe('menu: prices', () => {
  it('linePrice is the base plus the chosen option prices', () => {
    expect(linePrice(gyros, { 100: ['1002'], 101: ['1011'] })).toBe(7.8)
    expect(linePrice(gyros, {})).toBe(7)
  })

  it('a per-kilo item is priced by weight in grams (1000 g = the listed price)', () => {
    expect(linePrice(fish, {}, 500)).toBe(12)
    expect(linePrice(fish, {}, 1500)).toBe(36)
  })

  it('a line and the cart total are unit price times quantity, summed', () => {
    const lines = addToCart([], gyros, { quantity: 2, extras: [{ name: 'Ψωμάκι', price: 0.5 }] })
    expect(lineTotal(lines[0])).toBe(15)
    const more = addToCart(lines, items[20], {})
    expect(cartTotal(more)).toBe(17)
  })
})

describe('menu: the cart', () => {
  it('merges a line with the same item, note, weight and extras; anything else is a new line', () => {
    let lines = addToCart([], gyros, { extras: [{ name: 'Πίτα', price: 0 }] })
    lines = addToCart(lines, gyros, { extras: [{ name: 'Πίτα', price: 0 }] })
    expect(lines).toHaveLength(1)
    expect(lines[0].quantity).toBe(2)
    lines = addToCart(lines, gyros, { extras: [{ name: 'Ψωμάκι', price: 0.5 }] })
    lines = addToCart(lines, gyros, { extras: [{ name: 'Πίτα', price: 0 }], notes: 'κομμένο' })
    expect(lines).toHaveLength(3)
  })

  it('a drink is timing 6, everything else 1', () => {
    const lines = addToCart(addToCart([], gyros, {}), items[20], {})
    expect(lines.map((l) => l.timing)).toEqual([1, 6])
  })

  it('stepLine changes a quantity and removes the line at zero', () => {
    const lines = addToCart([], gyros, {})
    const up = stepLine(lines, lines[0].key, 1)
    expect(up[0].quantity).toBe(2)
    expect(stepLine(up, up[0].key, -2)).toEqual([])
  })

  it('createBody is the shape POST /take-out/create reads', () => {
    const lines = addToCart(addToCart([], fish, { weight: 800 }), gyros, { quantity: 2, notes: 'x', extras: [{ name: 'Πίτα', price: 0 }] })
    expect(createBody(lines, 'χωρίς αλάτι', true)).toEqual({
      notes: 'χωρίς αλάτι',
      markAsPaid: true,
      orderEntries: [
        { menuItem: { id: 12 }, quantity: 1, timing: 1, notes: '', weight: 800, orderEntryExtras: [] },
        { menuItem: { id: 10 }, quantity: 2, timing: 1, notes: 'x', weight: null, orderEntryExtras: [{ name: 'Πίτα', price: 0 }] },
      ],
    })
  })

  it('printEntriesOf keeps the whole item (names, position, printers) for the composer', () => {
    const [entry] = printEntriesOf(addToCart([], gyros, { extras: [{ name: 'Πίτα', price: 0 }] }))
    expect(entry.menuItem.printers).toEqual(gyros.printers)
    expect(entry).toMatchObject({ quantity: 1, timing: 1, menuItemPrice: 7, orderEntryExtras: [{ name: 'Πίτα', price: 0 }], weight: null })
  })
})

describe('menu: reading it', () => {
  afterEach(() => vi.unstubAllGlobals())

  it('names: Greek first, else the first, else the id', () => {
    expect(nameOf({ id: 1, translations: [{ language: 'en', name: 'Cola' }, { language: 'el', name: 'Κόλα' }] })).toBe('Κόλα')
    expect(nameOf({ id: 1, translations: [{ language: 'en', name: 'Cola' }] })).toBe('Cola')
    expect(nameOf({ id: 7, translations: [] })).toBe('#7')
  })

  it('the query keeps the alias the floor depends on and names the Take Out menu once', () => {
    expect(MENU_QUERY).toContain('printers: effectivePrinters')
    expect(MENU_QUERY.match(/menuSections\(menu: "Take Out"\)/g)).toHaveLength(1)
    expect(MENU_QUERY).not.toContain('${')
  })

  it('POSTs the raw query and returns the sections that have items', async () => {
    const fetchMock = vi.fn(async () => ({
      ok: true, status: 200,
      json: async () => ({ data: { menuSections: [
        { id: 1, translations: [{ language: 'el', name: 'Ψητά' }], menuItems: [{ id: 10, translations: [] }] },
        { id: 2, translations: [{ language: 'el', name: 'Άδεια' }], menuItems: [] },
      ] } }),
    }))
    vi.stubGlobal('fetch', fetchMock)
    const sections = await fetchMenu()
    expect(sections).toEqual([{ id: 1, name: 'Ψητά', items: [{ id: 10, translations: [] }] }])
    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toBe('/admin/graph-ql?useCachedResults=true')
    expect(init.method).toBe('POST')
    expect(init.body).toBe(MENU_QUERY)
  })

  it('rejects when GraphQL answers errors', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => ({ ok: true, status: 200, json: async () => ({ errors: [{ message: 'x' }] }) })))
    await expect(fetchMenu()).rejects.toThrow()
  })
})
