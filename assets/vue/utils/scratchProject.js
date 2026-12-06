/**
 * A submitted project is plain text, not executable HTML. Copy only the numeric
 * project identifier into a canonical URL on Scratch's public origin.
 */
export function parseScratchProjectUrl(value) {
  if (typeof value !== "string") return null

  const match = /^https:\/\/scratch\.mit\.edu\/projects\/([1-9][0-9]{0,14})(?:\/embed)?\/?(?:[?#][^\s<>"'\\]*)?$/i.exec(
    value.trim(),
  )
  if (!match) return null

  const url = `https://scratch.mit.edu/projects/${match[1]}/`

  return { url, embedUrl: `${url}embed` }
}

/** Find the first public project link in teacher-authored question content. */
export function findScratchExampleUrl(html) {
  if (typeof html !== "string" || !html.toLowerCase().includes("scratch.mit.edu")) return null

  const directProject = parseScratchProjectUrl(html)
  if (directProject) return directProject.url

  // A template is inert: its contents are never mounted or executed. Inspect
  // only link attributes and paragraphs that contain a standalone project URL.
  const template = document.createElement("template")
  template.innerHTML = html

  for (const element of template.content.querySelectorAll("a[href], p")) {
    const value = element.tagName === "A" ? element.getAttribute("href") : element.textContent
    const project = parseScratchProjectUrl(value)
    if (project) return project.url
  }

  return null
}

export function scratchEmbedsEnabled(getSetting) {
  const enabled = (value) => ["1", "true", "yes", "on"].includes(String(value ?? "").trim().toLowerCase())

  return enabled(getSetting("editor.enabled_insertHtml")) && enabled(getSetting("editor.enable_iframe_inclusion"))
}
