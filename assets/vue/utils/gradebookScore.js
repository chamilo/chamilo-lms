/**
 * The points of a total depend on the weights, often small: with no decimals, 0.9 of 1 would read "1 / 1 (90%)". It
 * shows two decimals when the ones of the platform hide a part of the number.
 */
export function formatWeightedScore(value, decimals = 0) {
  const number = Number(value)
  if (null === value || undefined === value || !Number.isFinite(number)) {
    return "-"
  }
  const rounded = Number(number.toFixed(Math.max(2, decimals)))

  return Number(number.toFixed(decimals)) === rounded ? number.toFixed(decimals) : String(rounded)
}
