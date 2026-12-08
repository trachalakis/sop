// Pure money helpers of the Orders app. Every amount is INTEGER CENTS; nothing here sums a figure the server owns
// (totals, paid, dues) — these only turn what the waiter types or picks into cents, and lay out an even split the way
// the server will (`OrderMoney::shares`).

/** "12,50", "12.50", "12,5", "12" → integer cents; anything else (empty, negative, 3 decimals, letters) → null. */
export function parseEuros(text) {
  const s = String(text ?? '').trim()
  const m = /^(\d{1,6})(?:[.,](\d{1,2}))?$/.exec(s)
  if (!m) return null
  return Number(m[1]) * 100 + Number((m[2] || '').padEnd(2, '0'))
}

/**
 * `base` cents split `count` ways, as `OrderMoney::shares` does: each share is the floor, the last takes the
 * remainder, so the shares always add up to `base` exactly.
 */
export function shares(base, count) {
  const b = Math.max(0, Math.trunc(Number(base) || 0))
  const n = Math.max(1, Math.trunc(Number(count) || 1))
  const each = Math.floor(b / n)
  const out = Array(n).fill(each)
  out[n - 1] = b - each * (n - 1)
  return out
}

/** The euro notes a cash tender is rounded up to, in cents. */
const STEPS = [500, 1000, 2000, 5000]

/**
 * The "Cash received" buttons for an amount: exactly the amount (label 'exact'), then the amount rounded up to the
 * next 5, 10, 20 and 50 euros — de-duplicated, the first four kept. `[{label: 'exact'|null, cents}]`.
 */
export function tenderPresets(amountCents) {
  const amount = Math.max(0, Math.trunc(Number(amountCents) || 0))
  const out = [{ label: 'exact', cents: amount }]
  for (const step of STEPS) {
    const cents = Math.ceil(amount / step) * step
    if (!out.some((o) => o.cents === cents)) out.push({ label: null, cents })
  }
  return out.slice(0, 4)
}
