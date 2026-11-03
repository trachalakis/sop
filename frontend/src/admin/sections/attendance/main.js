// Placeholder entry: the Who's working page's Vue app lands with the real section (Task 3). Until then it mounts
// nothing, which keeps `vite_asset('src/admin/sections/attendance/main.js')` resolvable so the page renders its shell.
// The props are parsed so a malformed payload still fails loudly here rather than later.
const el = document.getElementById('bo-app')
if (el) JSON.parse(el.dataset.props)
