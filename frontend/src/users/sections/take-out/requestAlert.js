/**
 * The new-request alert: an 880 Hz sine for ~400 ms (the legacy page's beep), so staff notice an online order arriving.
 *
 * One AudioContext, created lazily. Phones block audio until a tap, so `arm()` listens for the first user gesture and
 * creates/resumes the context there; a beep before that (or with no audio support) is silently skipped. Everything is
 * wrapped in try/catch: a blocked or failed context must never break the poll that asked for the beep.
 */
export const BEEP_HZ = 880
export const BEEP_MS = 400
const GESTURES = ['pointerdown', 'keydown', 'touchstart']

export function createRequestAlert() {
  let context = null
  let armed = false

  function ensure() {
    if (!context) {
      const Ctor = typeof window !== 'undefined' ? window.AudioContext || window.webkitAudioContext : null
      if (!Ctor) return null
      context = new Ctor()
    }
    if (context.state === 'suspended' && typeof context.resume === 'function') {
      const resumed = context.resume()
      if (resumed && typeof resumed.catch === 'function') resumed.catch(() => {})
    }
    return context
  }

  function onGesture() {
    try { ensure() } catch { /* no audio on this device */ }
    disarm()
  }

  function arm() {
    if (armed || typeof document === 'undefined') return
    armed = true
    for (const type of GESTURES) document.addEventListener(type, onGesture, { passive: true })
  }

  function disarm() {
    if (!armed) return
    armed = false
    for (const type of GESTURES) document.removeEventListener(type, onGesture)
  }

  function beep() {
    try {
      const ctx = ensure()
      if (!ctx) return
      const oscillator = ctx.createOscillator()
      oscillator.type = 'sine'
      oscillator.frequency.value = BEEP_HZ
      oscillator.connect(ctx.destination)
      oscillator.start()
      setTimeout(() => { try { oscillator.stop() } catch { /* already stopped */ } }, BEEP_MS)
    } catch {
      // blocked or failed: the poll goes on without a sound
    }
  }

  return { arm, disarm, beep }
}
