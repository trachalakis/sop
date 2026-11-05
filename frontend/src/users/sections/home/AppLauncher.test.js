import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import AppLauncher from './AppLauncher.vue'
import { APPS } from './fixtures.js'

describe('AppLauncher', () => {
  it("renders exactly the payload's apps as links to their href, in order", () => {
    const w = mount(AppLauncher, { props: { apps: APPS } })
    const tiles = w.findAll('a')
    expect(tiles.map((a) => a.attributes('href'))).toEqual(APPS.map((a) => a.href))
    expect(tiles.map((a) => a.text())).toEqual(APPS.map((a) => a.label))
    expect(tiles.map((a) => a.attributes('data-app'))).toEqual(APPS.map((a) => a.key))
  })

  it('draws no tiles for no apps, and invents none', () => {
    const w = mount(AppLauncher, { props: { apps: [] } })
    expect(w.findAll('a')).toHaveLength(0)
    expect(w.text()).toBe('')
  })

  it('a subset renders only that subset: nothing dimmed or locked stands in for a missing app', () => {
    const w = mount(AppLauncher, { props: { apps: [APPS[3]] } })
    expect(w.findAll('a')).toHaveLength(1)
    expect(w.find('[aria-disabled]').exists()).toBe(false)
    expect(w.text()).not.toContain('Διαχείριση')
  })

  it('gives each known app an icon and an unknown key still renders as a link', () => {
    const w = mount(AppLauncher, { props: { apps: [...APPS, { key: 'new', label: 'Νέο', href: '/new' }] } })
    const tiles = w.findAll('a')
    expect(tiles).toHaveLength(APPS.length + 1)
    for (const a of tiles) expect(a.find('svg').exists()).toBe(true)
  })
})
