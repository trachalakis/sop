// Keeps the sidebar's menu sub-links in step with the selected menu. The sidebar is rendered once by the server
// (`bo_shell.twig`), but the Menus page selects menus client-side (`useUrlState` replaces `?menu=` with no reload),
// so without this the highlight would freeze on whatever the first paint showed.

const MENUS_PATH = '/admin/menus'

/** The `?menu=` id carried by a sub-link's href, or null. */
function menuIdOf(link) {
  const query = (link.getAttribute('href') || '').split('?')[1] || ''
  return new URLSearchParams(query).get('menu')
}

/** Highlight the one menu sub-link whose id matches the current `?menu=` (only on the Menus page). */
export function syncMenuNav() {
  const onMenus = window.location.pathname === MENUS_PATH
  const current = new URLSearchParams(window.location.search).get('menu')
  for (const link of document.querySelectorAll('.bo-sidebar__link.is-sub')) {
    const id = menuIdOf(link)
    const active = onMenus && id !== null && id === current
    link.classList.toggle('is-active', active)
    if (active) link.setAttribute('aria-current', 'page')
    else link.removeAttribute('aria-current')
  }
}

/** Listen for the url changing under the page (useUrlState's `bo:urlchange`, and back/forward). */
export function initSidebarNav() {
  window.addEventListener('bo:urlchange', syncMenuNav)
  window.addEventListener('popstate', syncMenuNav)
}
