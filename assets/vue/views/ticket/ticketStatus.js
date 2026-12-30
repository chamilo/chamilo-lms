/**
 * Type of the tag that shows the status of a ticket.
 *
 * @param {string|number|null|undefined} code
 * @returns {string}
 */
export function ticketStatusType(code) {
  switch (String(code || "")) {
    case "1":
      return "info"
    case "2":
    case "3":
      return "warning"
    case "5":
      return "success"
    default:
      return "neutral"
  }
}
