const YOUTUBE_HOSTS = new Set(["youtube.com", "www.youtube.com", "youtube-nocookie.com", "www.youtube-nocookie.com"])
const adaptedMedia = new WeakSet()
const constrainedWidths = new WeakSet()

function isVideoIframe(frame) {
  if (frame.hasAttribute("srcdoc")) return false
  try {
    const url = new URL(frame.getAttribute("src"), frame.ownerDocument.baseURI)
    if (!["http:", "https:"].includes(url.protocol)) return false

    return (
      (YOUTUBE_HOSTS.has(url.hostname) && url.pathname.startsWith("/embed/")) ||
      (url.hostname === "player.vimeo.com" && url.pathname.startsWith("/video/"))
    )
  } catch {
    return false
  }
}

function pixelSize(value) {
  const size = String(value ?? "").trim()
  return /^\d+(?:\.\d+)?(?:px)?$/i.test(size) ? Number.parseFloat(size) : 0
}

function authoredSize(element, property) {
  return element.style[property] || element.getAttribute(property) || ""
}

function hasPositionedLayout(element, view) {
  for (let parent = element; parent; parent = parent.parentElement) {
    if (["absolute", "fixed"].includes(view.getComputedStyle(parent).position)) return true
  }
  return false
}

function constrainWidth(element, view) {
  if (constrainedWidths.has(element)) return

  const maxWidth = view.getComputedStyle(element).maxWidth
  const boundedWidth = maxWidth === "none" || maxWidth === "100%" ? "100%" : `min(100%, ${maxWidth})`
  element.style.setProperty("box-sizing", "border-box", "important")
  element.style.setProperty("min-width", "0", "important")
  // Preserve a narrower author-defined maximum rather than enlarging the media.
  if (view.CSS.supports("max-width", boundedWidth)) {
    element.style.setProperty("max-width", boundedWidth, "important")
  }
  constrainedWidths.add(element)
}

function adaptMedia(element, view) {
  // Do not interfere with positioned players or responsive wrappers that fill their height.
  if (
    adaptedMedia.has(element) ||
    hasPositionedLayout(element, view) ||
    authoredSize(element, "height").endsWith("%")
  ) {
    return false
  }

  const width = pixelSize(authoredSize(element, "width"))
  const height = pixelSize(authoredSize(element, "height"))
  const embeddedFrame = element.localName === "iframe"
  const style = element.style

  // Keep the author's width on desktop; only constrain it to the available space.
  constrainWidth(element, view)
  if (embeddedFrame) {
    if (!style.aspectRatio && view.getComputedStyle(element).aspectRatio === "auto") {
      style.setProperty("aspect-ratio", width && height ? `${width} / ${height}` : "16 / 9")
    }
  }
  style.setProperty("height", "auto", "important")

  // Fixed-width wrappers inserted by HTML editors must shrink as well. Do not
  // alter tables, positioned layouts, or unrelated content outside this ancestry.
  for (
    let parent = element.parentElement;
    parent && parent !== element.ownerDocument.body;
    parent = parent.parentElement
  ) {
    if (["div", "figure", "p", "section"].includes(parent.localName) && pixelSize(authoredSize(parent, "width"))) {
      constrainWidth(parent, view)
    }
  }

  adaptedMedia.add(element)
  return true
}

// Adapt only the rendered DOM of accessible HTML documents, never stored HTML.
// The caller restricts this to course documents, not SCORM or external tools.
export function makeEmbeddedVideosResponsive(frame) {
  if (!frame || frame.hasAttribute("sandbox")) return 0

  let document
  try {
    document = frame.contentDocument
  } catch {
    return 0
  }
  if (!document || document.contentType !== "text/html" || !document.defaultView) return 0

  let adapted = 0
  for (const media of document.querySelectorAll("iframe[src], video")) {
    if (media.localName === "iframe" && !isVideoIframe(media)) continue
    if (adaptMedia(media, document.defaultView)) adapted += 1
  }

  return adapted
}
