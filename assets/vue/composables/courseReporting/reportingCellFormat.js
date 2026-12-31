import { useFormatDate } from "../formatDate"

/**
 * Values of the course reports, as the API sends them, in the format of their column.
 */
export function useReportingCellFormat() {
  const { numericDatetime } = useFormatDate()

  function formatDuration(value) {
    const seconds = Math.max(0, Number(value || 0))
    const hours = Math.floor(seconds / 3600)
    const minutes = Math.floor((seconds % 3600) / 60)
    const remaining = seconds % 60
    return [hours, minutes, remaining].map((part) => String(part).padStart(2, "0")).join(":")
  }

  function formatValue(value, type) {
    if (value === undefined || value === null || value === "") {
      return "-"
    }
    if (type === "duration") {
      return formatDuration(value)
    }
    if (type === "percent") {
      return `${Number(value || 0)
        .toFixed(2)
        .replace(/\.00$/, "")}%`
    }
    if (type === "datetime") {
      // A date without time has no time zone to convert.
      if (/^\d{4}-\d{2}-\d{2}$/.test(value)) {
        return new Date(`${value}T00:00:00`).toLocaleDateString()
      }
      // The API sends UTC dates as "Y-m-d H:i:s".
      return numericDatetime(String(value).replace(" ", "T")) || String(value)
    }
    if (Array.isArray(value)) {
      return value.join(", ")
    }
    return String(value)
  }

  return { formatDuration, formatValue }
}
