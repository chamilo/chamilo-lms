// How the learning path reports write the times, dates and percentages of the API.

export function formatDuration(totalSeconds) {
  const seconds = Math.max(0, Number(totalSeconds || 0))
  const hours = Math.floor(seconds / 3600)
  const minutes = Math.floor((seconds % 3600) / 60)
  const remainingSeconds = Math.floor(seconds % 60)

  return [hours, minutes, remainingSeconds].map((value) => String(value).padStart(2, "0")).join(":")
}

export function formatDate(timestamp) {
  const value = Number(timestamp || 0)
  if (!value) {
    return "-"
  }

  return new Intl.DateTimeFormat(undefined, {
    dateStyle: "short",
    timeStyle: "short",
  }).format(new Date(value * 1000))
}

export function formatPercentage(value) {
  if (value === null || value === undefined || Number.isNaN(Number(value))) {
    return "-"
  }

  return `${Number(value).toFixed(Number(value) % 1 === 0 ? 0 : 1)}%`
}
