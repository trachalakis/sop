// Placeholder entry: the Reservations screens arrive in later tasks. It reads the page's props so a malformed
// payload fails loudly here rather than later, and mounts nothing.
const el = document.getElementById('users-app')
JSON.parse(el.dataset.props)
