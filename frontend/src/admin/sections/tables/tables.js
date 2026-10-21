/** Highest trailing integer across names + 1; 1 when none. */
export function nextTableNumber(names) {
  let max = 0
  for (const name of names) {
    const match = /(\d+)\s*$/.exec(String(name))
    if (match) max = Math.max(max, parseInt(match[1], 10))
  }
  return max + 1
}

/** Returns a copy with items at index and index+dir swapped; unchanged if out of range. */
export function moveInList(list, index, dir) {
  const target = index + dir
  if (target < 0 || target >= list.length || index < 0 || index >= list.length) return list
  const copy = list.slice()
  ;[copy[index], copy[target]] = [copy[target], copy[index]]
  return copy
}
