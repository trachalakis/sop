import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import RightNow from './RightNow.vue'
import { payload, emptyPayload } from './fixtures.js'

const mountPanel = (rightNow = payload().rightNow) => mount(RightNow, { props: { rightNow } })
const row = (w, key) => w.find(`[data-test="row-${key}"]`)

describe('RightNow', () => {
  it('renders the four live rows from the payload', () => {
    const w = mountPanel()
    expect(w.findAll('[data-test^="row-"]')).toHaveLength(4)

    expect(row(w, 'tables').find('[data-test="badge"]').text()).toBe('6')
    expect(row(w, 'tables').find('[data-test="sub"]').text()).toBe('17 πελάτες καθισμένοι')
    expect(row(w, 'tables').find('[data-test="value"]').text()).toBe('€428 τρέχουν')

    expect(row(w, 'reservations').find('[data-test="badge"]').text()).toBe('3')
    expect(row(w, 'reservations').find('[data-test="sub"]').text()).toBe('επόμενη 21:30 · Νικολάου, 8')
    expect(row(w, 'reservations').find('[data-test="value"]').text()).toBe('13 άτομα')

    expect(row(w, 'takeaway').find('[data-test="badge"]').text()).toBe('3')
    expect(row(w, 'takeaway').find('[data-test="value"]').text()).toBe('€68,70')

    expect(row(w, 'printers').find('[data-test="badge"]').text()).toBe('2')
    expect(row(w, 'printers').find('[data-test="value"]').text()).toBe('έλεγχος')
  })

  it('has no delivery row', () => {
    expect(mountPanel().text()).not.toMatch(/delivery|παράδοση|ντελίβερι/i)
  })

  it('links each row to where it is handled', () => {
    const w = mountPanel()
    expect(row(w, 'printers').attributes('href')).toBe('/admin/printers')
    expect(row(w, 'reservations').attributes('href')).toBe('/reservations-app/')
  })

  it('says each row is quiet when its count is zero', () => {
    const w = mountPanel(emptyPayload().rightNow)
    expect(row(w, 'tables').find('[data-test="sub"]').text()).toBe('Κανένα ανοιχτό τραπέζι')
    expect(row(w, 'reservations').find('[data-test="sub"]').text()).toBe('Καμία κράτηση για αργότερα')
    expect(row(w, 'takeaway').find('[data-test="sub"]').text()).toBe('Τίποτα για παραλαβή')
    expect(row(w, 'printers').find('[data-test="sub"]').text()).toBe('Όλοι οι εκτυπωτές απαντούν')
    expect(row(w, 'printers').find('[data-test="value"]').exists()).toBe(false)
  })

  it('names a single reservation guest in the singular', () => {
    const rn = payload().rightNow
    rn.reservations = { count: 1, guests: 1, next: { time: '22:00', name: 'Παπά', size: 1 } }
    expect(row(mountPanel(rn), 'reservations').find('[data-test="value"]').text()).toBe('1 άτομο')
  })
})
