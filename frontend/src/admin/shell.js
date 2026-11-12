import './styles/index.css'
import { initSidebarNav } from './sidebarNav.js'

// Keep the sidebar's menu highlight in step with client-side menu selection on the Menus page.
initSidebarNav()

// Mobile sidebar toggle. The sidebar markup lives in src/templates/admin/partials/bo_shell.twig.
document.addEventListener('DOMContentLoaded', () => {
  const sidebar = document.querySelector('.bo-sidebar')
  const toggle = document.querySelector('.bo-sidebar__toggle')
  if (!sidebar || !toggle) return
  toggle.addEventListener('click', () => {
    const open = sidebar.classList.toggle('is-open')
    toggle.setAttribute('aria-expanded', open ? 'true' : 'false')
  })
})
