const stack = []
let listening = false

function onKeydown(e) {
  if (e.key !== 'Escape' || stack.length === 0) return
  stack[stack.length - 1]()
}

export function pushOverlay(onClose) {
  if (!listening) {
    window.addEventListener('keydown', onKeydown)
    listening = true
  }
  const handler = () => onClose()
  stack.push(handler)
  return function unregister() {
    const i = stack.indexOf(handler)
    if (i !== -1) stack.splice(i, 1)
  }
}
