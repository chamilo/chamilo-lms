/**
 * The text of an HTML content. Parsed in an inert document (DOMParser), never assigned to a live element's innerHTML,
 * so handlers such as <img onerror> of a stored content never run.
 */
export function stripHtml(html) {
  if (!html) return ""
  return (new DOMParser().parseFromString(html, "text/html").body.textContent || "").trim()
}

export function makeExcerpt(html, max = 160) {
  const text = stripHtml(html).replace(/\s+/g, " ").trim()
  return text.length > max ? text.slice(0, max) + "…" : text
}
