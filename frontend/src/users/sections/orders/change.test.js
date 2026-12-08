import { describe, it, expect } from 'vitest'
import {
  REASON_KEYS, confirmLabel, discountLimit, isValid, moveAmount, nextFamily, parseCents, reasonText, summary,
} from './change.js'
import { line } from './fixtures.js'

const nb = (s) => s.replace(/ /g, ' ')
const sum = (state) => {
  const s = summary(state)
  return { ...s, text: nb(s.text) }
}

describe('change.summary', () => {
  it('no change', () => {
    expect(sum({ sent: 2, quantity: 2, unit: 500 })).toEqual({ text: 'Καμία αλλαγή', tone: 'none' })
  })
  it('decrease, partial: how many go and the new line total', () => {
    expect(sum({ sent: 3, quantity: 2, unit: 500 })).toEqual({ text: '1 θα ακυρωθεί · νέο σύνολο γραμμής 10,00 €', tone: 'cut' })
    expect(sum({ sent: 4, quantity: 1, unit: 500 }).text).toBe('3 θα ακυρωθούν · νέο σύνολο γραμμής 5,00 €')
  })
  it('decrease to 0: all of them, and what leaves the bill', () => {
    expect(sum({ sent: 2, quantity: 0, unit: 500 })).toEqual({ text: 'Και τα 2 θα ακυρωθούν και θα φύγουν από τον λογαριασμό (−10,00 €)', tone: 'cut' })
    expect(sum({ sent: 1, quantity: 0, unit: 450 }).text).toBe('Θα ακυρωθεί και θα φύγει από τον λογαριασμό (−4,50 €)')
  })
  it('increase on a held line: on hold like the rest', () => {
    expect(sum({ sent: 2, quantity: 3, unit: 500, held: true })).toEqual({ text: '1 ακόμα θα προστεθεί, σε αναμονή όπως τα υπόλοιπα · +5,00 €', tone: 'add' })
  })
  it('increase on a sent line: to the kitchen now', () => {
    expect(sum({ sent: 2, quantity: 4, unit: 500, held: false }).text).toBe('2 ακόμα θα προστεθούν, στέλνονται τώρα στην κουζίνα · +10,00 €')
  })
})

describe('change.isValid / confirmLabel', () => {
  const st = (extra) => ({ sent: 2, quantity: 2, reason: null, otherText: '', held: false, ...extra })

  it('no change: disabled, "Confirm change"', () => {
    expect(isValid(st())).toBe(false)
    expect(confirmLabel(st())).toBe('Επιβεβαίωση αλλαγής')
  })
  it('reducing without a reason: disabled and says to pick one', () => {
    expect(isValid(st({ quantity: 1 }))).toBe(false)
    expect(confirmLabel(st({ quantity: 1 }))).toBe('Διαλέξτε λόγο για να συνεχίσετε')
  })
  it('reducing with "Other" and no (or blank, or too long) text: disabled and says to describe it', () => {
    for (const otherText of ['', '   ', 'x'.repeat(256)]) {
      expect(isValid(st({ quantity: 1, reason: 'other', otherText }))).toBe(false)
      expect(confirmLabel(st({ quantity: 1, reason: 'other', otherText }))).toBe('Περιγράψτε τον λόγο για να συνεχίσετε')
    }
  })
  it('reducing with a reason: "Cancel N · reason"', () => {
    expect(isValid(st({ quantity: 0, reason: 'tooLong' }))).toBe(true)
    expect(confirmLabel(st({ quantity: 0, reason: 'tooLong' }))).toBe('Ακύρωση 2 · Άργησε πολύ')
    expect(isValid(st({ quantity: 1, reason: 'other', otherText: ' έπεσε ' }))).toBe(true)
    expect(confirmLabel(st({ quantity: 1, reason: 'other', otherText: ' έπεσε ' }))).toBe('Ακύρωση 1 · έπεσε')
  })
  it('increase: "Add N more", "(on hold)" only for a held line; needs no reason', () => {
    expect(isValid(st({ quantity: 3 }))).toBe(true)
    expect(confirmLabel(st({ quantity: 3 }))).toBe('Προσθήκη 1 ακόμα')
    expect(confirmLabel(st({ quantity: 4, held: true }))).toBe('Προσθήκη 2 ακόμα (σε αναμονή)')
  })
  it('out of 0…99 is never valid', () => {
    expect(isValid(st({ quantity: 100 }))).toBe(false)
    expect(isValid(st({ quantity: -1, reason: 'mistake' }))).toBe(false)
  })
})

describe('change helpers', () => {
  it('six reasons in the design\'s order; the Greek label is the recorded text, Other the typed one', () => {
    expect(REASON_KEYS).toEqual(['changedMind', 'mistake', 'tooLong', 'outOfStock', 'quality', 'other'])
    expect(REASON_KEYS.map((k) => reasonText(k, ''))).toEqual([
      'Ο πελάτης άλλαξε γνώμη', 'Καταχωρήθηκε κατά λάθος', 'Άργησε πολύ', 'Εξαντλήθηκε', 'Παράπονο για την ποιότητα', '',
    ])
    expect(reasonText('other', '  σπασμένο πιάτο ')).toBe('σπασμένο πιάτο')
    expect(reasonText(null)).toBe('')
  })

  it('parseCents accepts comma and dot, returns integer cents', () => {
    expect(parseCents('2,50')).toBe(250)
    expect(parseCents('2.50')).toBe(250)
    expect(parseCents('2,5')).toBe(250)
    expect(parseCents('2')).toBe(200)
    expect(parseCents(' 0,10 ')).toBe(10)
    expect(parseCents('0.07')).toBe(7)
    for (const bad of ['', '-1', '2,555', 'abc', '2,', ',5', '1e3']) expect(parseCents(bad)).toBeNull()
  })

  it('discountLimit is the undiscounted line total', () => {
    expect(discountLimit(line(1, 'x', { quantity: 2, unit: 450, total: 700, discount: 200 }))).toBe(900)
    expect(discountLimit(line(1, 'x', { quantity: 1, unit: 200, total: 0, discount: 200, onTheHouse: true }))).toBe(200)
  })

  it('nextFamily is the smallest unused number', () => {
    expect(nextFamily([])).toBe(1)
    expect(nextFamily([{ n: 1 }, { n: 2 }])).toBe(3)
    expect(nextFamily([{ n: 1 }, { n: 3 }])).toBe(2)
  })

  it('moveAmount: the line total when moving whole, unit × n otherwise', () => {
    const l = line(1, 'x', { quantity: 3, unit: 500, total: 1300, discount: 200 })
    expect(moveAmount(l, 3)).toBe(1300)
    expect(moveAmount(l, 2)).toBe(1000)
  })
})
