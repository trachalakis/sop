import { describe, it, expect, beforeEach, afterEach } from 'vitest'
import { syncSidebarNav } from './sidebarNav.js'

function setupSidebar() {
  document.body.innerHTML = `
    <aside class="bo-sidebar">
      <a class="bo-sidebar__link" href="/admin/menus" data-test="menus">Μενού</a>
      <a class="bo-sidebar__link is-sub" href="/admin/menus?menu=1" data-test="m1">Breakfast</a>
      <a class="bo-sidebar__link is-sub" href="/admin/menus?menu=2" data-test="m2">Take Out</a>
      <a class="bo-sidebar__link" href="/admin/supplies" data-test="supplies">Προμήθειες</a>
      <a class="bo-sidebar__link is-sub" href="/admin/supplies?tab=suppliers" data-test="suppliers">Προμηθευτές</a>
      <a class="bo-sidebar__link" href="/admin/staff" data-test="staff">Προσωπικό</a>
    </aside>`
}
const at = (test) => document.querySelector(`[data-test="${test}"]`)
const active = () => [...document.querySelectorAll('.bo-sidebar__link.is-active')].map((a) => a.dataset.test)

describe('syncSidebarNav', () => {
  beforeEach(setupSidebar)
  afterEach(() => history.replaceState(null, '', '/'))

  describe('menus', () => {
    it('highlights the sub-link whose id matches ?menu=, and only it', () => {
      history.replaceState(null, '', '/admin/menus?menu=2')
      syncSidebarNav()
      expect(active()).toEqual(['m2'])
      expect(at('m2').getAttribute('aria-current')).toBe('page')
      expect(at('menus').classList.contains('is-active')).toBe(false) // the parent loses to the more specific sub
    })

    it('moves the highlight when the selected menu changes', () => {
      history.replaceState(null, '', '/admin/menus?menu=2')
      syncSidebarNav()
      history.replaceState(null, '', '/admin/menus?menu=1')
      syncSidebarNav()
      expect(active()).toEqual(['m1'])
    })

    it('falls back to the parent "Μενού" when ?menu= matches no sub-link', () => {
      history.replaceState(null, '', '/admin/menus?menu=999')
      syncSidebarNav()
      expect(active()).toEqual(['menus'])
      expect(document.querySelector('.bo-sidebar__link.is-sub.is-active')).toBeNull()
    })

    it('extra query params do not break the match', () => {
      history.replaceState(null, '', '/admin/menus?menu=2&cat=5&item=9')
      syncSidebarNav()
      expect(active()).toEqual(['m2'])
    })
  })

  describe('supplies', () => {
    it('highlights Προμηθευτές on ?tab=suppliers, Προμήθειες otherwise', () => {
      history.replaceState(null, '', '/admin/supplies?tab=suppliers')
      syncSidebarNav()
      expect(active()).toEqual(['suppliers'])
      expect(at('suppliers').getAttribute('aria-current')).toBe('page')

      history.replaceState(null, '', '/admin/supplies')
      syncSidebarNav()
      expect(active()).toEqual(['supplies'])
      expect(at('suppliers').hasAttribute('aria-current')).toBe(false)
    })

    it('treats a non-suppliers tab as the Προμήθειες (default) tab', () => {
      history.replaceState(null, '', '/admin/supplies?tab=&supplier=3')
      syncSidebarNav()
      expect(active()).toEqual(['supplies'])
    })
  })

  it('touches nothing on a page that is not url-synced', () => {
    history.replaceState(null, '', '/admin/staff?menu=2')
    syncSidebarNav()
    expect(active()).toEqual([]) // the staff link keeps its server-rendered state (inactive here)
  })
})
