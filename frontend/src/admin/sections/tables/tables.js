export { moveInList } from '../../lib/list.js'

/** Highest trailing integer across names + 1; 1 when none. */
export function nextTableNumber(names) {
  let max = 0
  for (const name of names) {
    const match = /(\d+)\s*$/.exec(String(name))
    if (match) max = Math.max(max, parseInt(match[1], 10))
  }
  return max + 1
}
