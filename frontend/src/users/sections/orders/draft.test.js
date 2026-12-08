import { describe, it, expect } from 'vitest'
import {
  addConfigured, addFamily, addPlain, counts, emptyDraft, familiesOf, indexMenu, isDraftShape, lineTotal, lineUnit, missingFor,
  needsSheet, plainLineOf, pruneToMenu, reassign, removeLine, removePlain, roundTotal, toBody, toggleHold, updateLine,
} from './draft.js'
import { menuFixture, menuItem } from './fixtures.js'

const menu = menuFixture()
const idx = indexMenu(menu)
const item = (id) => idx.get(id).item
const bread = item(501)
const salad = item(502)
const burger = item(601)
const fish = item(602)

describe('draft: plain taps', () => {
  it('merges taps per item and family, and keeps families apart', () => {
    let d = emptyDraft()
    d = addPlain(d, bread, 1)
    d = addPlain(d, bread, 1)
    d = addPlain(d, bread, 2)
    expect(d.lines.map((l) => [l.itemId, l.family, l.quantity, l.plain])).toEqual([[501, 1, 2, true], [501, 2, 1, true]])
    expect(plainLineOf(d, bread, 1).quantity).toBe(2)
    expect(plainLineOf(d, bread, 3)).toBeNull()
  })

  it('removePlain takes one away and drops the line at zero', () => {
    let d = addPlain(addPlain(emptyDraft(), bread, 1), bread, 1)
    d = removePlain(d, bread, 1)
    expect(d.lines[0].quantity).toBe(1)
    d = removePlain(d, bread, 1)
    expect(d.lines).toEqual([])
  })

  it('never changes its argument', () => {
    const d = emptyDraft()
    addPlain(d, bread, 1)
    expect(d.lines).toEqual([])
  })

  it('a tap stops merging into a line once it has been configured', () => {
    let d = addPlain(emptyDraft(), bread, 1)
    d = updateLine(d, d.lines[0].key, { note: 'χωρίς σουσάμι' })
    d = addPlain(d, bread, 1)
    expect(d.lines).toHaveLength(2)
  })
})

describe('draft: sheet saves', () => {
  it('each save is a separate line, never merged', () => {
    let d = emptyDraft()
    d = addConfigured(d, { item: burger, family: 1, quantity: 1, choiceIds: [41, 51] })
    d = addConfigured(d, { item: burger, family: 1, quantity: 1, choiceIds: [41, 51] })
    expect(d.lines).toHaveLength(2)
    expect(new Set(d.lines.map((l) => l.key)).size).toBe(2)
    expect(d.lines.every((l) => !l.plain)).toBe(true)
  })

  it('updateLine edits a line; quantity below 1 removes it; quantity is capped at 99', () => {
    let d = addConfigured(emptyDraft(), { item: burger, family: 1, quantity: 2, choiceIds: [41, 51] })
    const key = d.lines[0].key
    d = updateLine(d, key, { quantity: 3, hold: true, note: '  προσοχή ', choiceIds: [42, 52] })
    expect(d.lines[0]).toMatchObject({ quantity: 3, hold: true, note: 'προσοχή', choiceIds: [42, 52] })
    expect(updateLine(d, key, { quantity: 150 }).lines[0].quantity).toBe(99)
    expect(updateLine(d, key, { quantity: 0 }).lines).toEqual([])
  })

  it('toggleHold and removeLine', () => {
    let d = addPlain(emptyDraft(), bread, 1)
    const key = d.lines[0].key
    d = toggleHold(d, key)
    expect(d.lines[0].hold).toBe(true)
    expect(removeLine(d, key).lines).toEqual([])
  })
})

describe('draft: reassign', () => {
  it('all of a line moves it', () => {
    let d = addConfigured(emptyDraft(), { item: burger, family: 1, quantity: 2, choiceIds: [41, 51] })
    d = reassign(d, d.lines[0].key, 2, 2)
    expect(d.lines.map((l) => [l.family, l.quantity])).toEqual([[2, 2]])
  })

  it('part of a line SPLITS it, keeping choices, note, weight and hold', () => {
    let d = addConfigured(emptyDraft(), { item: fish, family: 1, quantity: 3, hold: true, note: 'καθαρό', weight: 350, choiceIds: [71] })
    d = reassign(d, d.lines[0].key, 1, 2)
    expect(d.lines.map((l) => [l.family, l.quantity, l.hold, l.note, l.weight, l.choiceIds])).toEqual([
      [1, 2, true, 'καθαρό', 350, [71]],
      [2, 1, true, 'καθαρό', 350, [71]],
    ])
    expect(d.lines[0].key).not.toBe(d.lines[1].key)
  })

  it('plain units join the target family\'s plain line for that item', () => {
    let d = addPlain(addPlain(addPlain(emptyDraft(), bread, 1), bread, 1), bread, 2)
    d = reassign(d, plainLineOf(d, bread, 1).key, 1, 2)
    expect(d.lines.map((l) => [l.family, l.quantity])).toEqual([[1, 1], [2, 2]])
  })
})

describe('draft: families', () => {
  it('next unused number, after the table\'s and the draft\'s', () => {
    let d = emptyDraft()
    let out = addFamily(d, [1, 2])
    expect(out.family).toBe(3)
    d = out.draft
    out = addFamily(d, [1, 2])
    expect(out.family).toBe(4)
    expect(familiesOf(out.draft, [1, 2])).toEqual([1, 2, 3, 4])
  })

  it('families of lines count too, and 1 is always there', () => {
    const d = addPlain(emptyDraft(), bread, 5)
    expect(familiesOf(d, [])).toEqual([1, 5])
    expect(addFamily(d, []).family).toBe(2)
  })
})

describe('draft: money preview mirrors OrderEntry::getPrice()', () => {
  it('a kg item: €30.00/kg × 350 g = 10.50, plus a €1.50 option = 12.00', () => {
    expect(lineUnit(fish, [], 350)).toBe(1050)
    expect(lineUnit(fish, [72], 350)).toBe(1200)
  })

  it('options are added per unit; string and int ids both match', () => {
    expect(lineUnit(salad, ['x8'], null)).toBe(900)
    expect(lineUnit(burger, [41, 53], null)).toBe(1350)
  })

  it('a line rounds to 10 cents, half up', () => {
    expect(lineTotal(1, 1234)).toBe(1230)
    expect(lineTotal(1, 1235)).toBe(1240)
    expect(lineTotal(3, 333.5)).toBe(1000) // 1000.5 → 1000
    expect(lineTotal(1, (1234 * 333) / 1000)).toBe(410) // 410.92
  })

  it('roundTotal sums the line totals, held lines included', () => {
    let d = addPlain(addPlain(emptyDraft(), bread, 1), bread, 1) // 900
    d = addConfigured(d, { item: fish, family: 2, quantity: 1, hold: true, weight: 333, choiceIds: [] }) // 999 → 1000
    expect(roundTotal(d, menu)).toBe(1900)
    expect(roundTotal(d, idx)).toBe(1900)
    expect(counts(d)).toEqual({ total: 3, now: 2, held: 1 })
  })
})

describe('draft: what blocks Save', () => {
  it('a required group with nothing picked names that group, in order', () => {
    expect(missingFor(burger, [])).toBe('Ψήσιμο')
    expect(missingFor(burger, [41])).toBe('Συνοδευτικό')
    expect(missingFor(burger, [41, 51])).toBeNull()
  })

  it('a required group allowing more than one is satisfied by one pick (the server requires one)', () => {
    expect(missingFor(burger, [41, 52])).toBeNull()
  })

  it('a kg item needs whole grams, 50–20000', () => {
    expect(missingFor(fish, [], null)).toBe('weight')
    expect(missingFor(fish, [], 49)).toBe('weight')
    expect(missingFor(fish, [], 20001)).toBe('weight')
    expect(missingFor(fish, [], 350.5)).toBe('weight')
    expect(missingFor(fish, [], 350)).toBeNull()
    expect(missingFor(salad, [], null)).toBeNull()
  })

  it('needsSheet: a required group or a kg price', () => {
    expect(needsSheet(burger)).toBe(true)
    expect(needsSheet(fish)).toBe(true)
    expect(needsSheet(salad)).toBe(false)
    expect(needsSheet(menuItem(1, 'x'))).toBe(false)
  })
})

describe('draft: the POST body', () => {
  it('lines in draft order, choice ids verbatim, weight only when set, notes trimmed', () => {
    let d = addPlain(emptyDraft(), bread, 1)
    d = addConfigured(d, { item: salad, family: 2, quantity: 2, hold: true, note: ' χωρίς λάδι ', choiceIds: ['x8'] })
    d = addConfigured(d, { item: fish, family: 1, quantity: 1, weight: 350, choiceIds: [72] })
    d = { ...d, note: '  πρώτα τα παιδιά ' }
    expect(toBody(d, 'key-1')).toEqual({
      clientKey: 'key-1',
      note: 'πρώτα τα παιδιά',
      lines: [
        { itemId: 501, family: 1, quantity: 1, hold: false, note: '', choiceIds: [] },
        { itemId: 502, family: 2, quantity: 2, hold: true, note: 'χωρίς λάδι', choiceIds: ['x8'] },
        { itemId: 602, family: 1, quantity: 1, hold: false, note: '', choiceIds: [72], weight: 350 },
      ],
    })
  })
})

describe('draft: stored values', () => {
  it('accepts a real draft and rejects garbage', () => {
    const d = addConfigured(addPlain(emptyDraft(), bread, 1), { item: fish, family: 1, weight: 300, choiceIds: [71] })
    expect(isDraftShape(JSON.parse(JSON.stringify(d)))).toBe(true)
    expect(isDraftShape(null)).toBe(false)
    expect(isDraftShape({ lines: 'x' })).toBe(false)
    expect(isDraftShape({ ...d, lines: [{ ...d.lines[0], quantity: 0 }] })).toBe(false)
    expect(isDraftShape({ ...d, lines: [{ ...d.lines[0], itemId: '501' }] })).toBe(false)
    expect(isDraftShape({ ...d, clientKey: 5 })).toBe(false)
  })

  it('pruneToMenu drops lines whose item left the menu', () => {
    let d = addPlain(emptyDraft(), bread, 1)
    d = addPlain(d, menuItem(999, 'Παλιό'), 1)
    expect(pruneToMenu(d, menu).lines.map((l) => l.itemId)).toEqual([501])
  })
})
