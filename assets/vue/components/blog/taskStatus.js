/**
 * Returns the BaseTag type for the status of a blog task assignment.
 *
 * @param {number|string} status - 0 open, 1 in progress, 2 waiting for validation, 3 done.
 * @returns {string}
 */
export function taskStatusType(status) {
  return { 1: "info", 2: "warning", 3: "success" }[Number(status)] ?? "neutral"
}
