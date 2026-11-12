import { describe, it, expect, beforeEach, afterEach } from 'vitest'
import { syncMenuNav } from './sidebarNav.js'

function setupSidebar() {
  document.body.innerHTML = `
    <aside class="bo-sidebar">
      <a class="bo-sidebar__link" href="/admin/menus" data-test="parent">Μενού</a>
      <a class="bo-sidebar__link is-sub" href="/admin/menus?menu=1" data-test="m1">Breakfast</a>
      <a class="bo-sidebar__link is-sub" href="/admin/menus?menu=2" data-test="m2">Take Out</a>
      <a class="bo-sidebar__link" href="/admin/staff" data-test="staff">Προσωπικό</a>
    </aside>`
}
const at = (test) => document.querySelector(`[data-test="${test}"]`)
const activeSubs = () => [...document.querySelectorAll('.bo-sidebar__link.is-sub.is-active')].map((a) => a.dataset.test)

describe('syncMenuNav', () => {
  beforeEach(setupSidebar)
  afterEach(() => history.replaceState(null, '', '/'))

  it('highlights the sub-link whose id matches ?menu= on the menus page, and only it', () => {
    history.replaceState(null, '', '/admin/menus?menu=2')
    syncMenuNav()
    expect(activeSubs()).toEqual(['m2'])
    expect(at('m2').getAttribute('aria-current')).toBe('page')
    expect(at('m1').hasAttribute('aria-current')).toBe(false)
    expect(at('parent').classList.contains('is-active')).toBe(false) // the parent is not touched
  })

  it('moves the highlight when the selected menu changes', () => {
    history.replaceState(null, '', '/admin/menus?menu=2')
    syncMenuNav()
    history.replaceState(null, '', '/admin/menus?menu=1')
    syncMenuNav()
    expect(activeSubs()).toEqual(['m1'])
  })

  it('highlights nothing when ?menu= names no sub-link', () => {
    history.replaceState(null, '', '/admin/menus?menu=999')
    syncMenuNav()
    expect(activeSubs()).toEqual([])
  })

  it('highlights nothing off the menus page, even with a ?menu= in the url', () => {
    history.replaceState(null, '', '/admin/staff?menu=2')
    syncMenuNav()
    expect(activeSubs()).toEqual([])
  })

  it('clears a stale highlight when ?menu= goes away', () => {
    history.replaceState(null, '', '/admin/menus?menu=2')
    syncMenuNav()
    history.replaceState(null, '', '/admin/menus')
    syncMenuNav()
    expect(activeSubs()).toEqual([])
  })
})
