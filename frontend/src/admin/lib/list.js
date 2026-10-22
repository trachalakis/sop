/** Returns a copy with items at index and index+dir swapped; unchanged if out of range. */
export function moveInList(list, index, dir) {
  const target = index + dir
  if (target < 0 || target >= list.length || index < 0 || index >= list.length) return list
  const copy = list.slice()
  ;[copy[index], copy[target]] = [copy[target], copy[index]]
  return copy
}
