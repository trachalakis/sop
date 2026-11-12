// Keeps the sidebar highlight in step with client-side navigation. The sidebar is rendered once by the server
// (`bo_shell.twig`), but a few pages change the url under it without a reload (`useUrlState` → `replaceState`):
// the Menus page selects a menu (`?menu=`), the Supplies page switches the Supplies/Suppliers tab (`?tab=`).
// Without this the highlight would freeze on whatever the first paint showed.

// Pages whose sidebar links are differentiated by query params and navigated client-side. Others are left to the
// server's `activeNavLink`; this never touches a link that is not on one of these paths.
const SYNCED_PATHS = ['/admin/menus', '/admin/supplies']

/** A link's href as {path, params}, resolved against the current origin so a relative href works. */
function hrefOf(link) {
  const url = new URL(link.getAttribute('href') || '', window.location.origin)
  return { path: url.pathname, params: url.searchParams }
}

/**
 * On a synced page, highlight the sidebar link that best matches the current url: the most specific one whose every
 * query param is present and equal in the url wins, and the link with no query params (e.g. "Μενού", "Προμήθειες")
 * is the fallback. Only links whose href path equals the current path are touched.
 */
export function syncSidebarNav() {
  const here = window.location.pathname
  if (!SYNCED_PATHS.includes(here)) return
  const current = new URLSearchParams(window.location.search)
  const group = [...document.querySelectorAll('.bo-sidebar__link')].filter((link) => hrefOf(link).path === here)

  let best = null
  let bestScore = -1
  for (const link of group) {
    const params = [...hrefOf(link).params]
    const matches = params.every(([key, value]) => current.get(key) === value)
    if (matches && params.length > bestScore) {
      best = link
      bestScore = params.length
    }
  }

  for (const link of group) {
    const active = link === best
    link.classList.toggle('is-active', active)
    if (active) link.setAttribute('aria-current', 'page')
    else link.removeAttribute('aria-current')
  }
}

/** Listen for the url changing under the page (useUrlState's `bo:urlchange`, and back/forward). */
export function initSidebarNav() {
  window.addEventListener('bo:urlchange', syncSidebarNav)
  window.addEventListener('popstate', syncSidebarNav)
}
