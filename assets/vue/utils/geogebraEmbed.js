/**
 * Accept a public GeoGebra material link, never user-supplied iframe markup.
 * Only the material identifier is copied into the generated HTML.
 */
export function buildGeoGebraEmbed(value) {
  const match = /^https:\/\/(?:www\.)?geogebra\.org\/m\/([A-Za-z0-9]{1,64})\/?(?:[?#][^\s]*)?$/i.exec(
    String(value ?? "").trim(),
  )
  if (!match) return null

  const materialId = match[1]
  const source = `https://www.geogebra.org/material/iframe/id/${materialId}/width/800/height/500/border/888888/sdz/true`
  const materialUrl = `https://www.geogebra.org/m/${materialId}`

  return `<p><iframe src="${source}" title="GeoGebra" width="800" height="500" style="border:0;max-width:100%" sandbox="allow-scripts allow-same-origin" loading="lazy" referrerpolicy="no-referrer"></iframe></p><p><a href="${materialUrl}" target="_blank" rel="noopener noreferrer">GeoGebra</a></p>`
}

/** Preserve sandbox without replacing other iframe attributes in the editor schema. */
export function preserveGeoGebraIframeSandbox(raw) {
  const rules = String(raw ?? "")
    .split(",")
    .map((rule) => rule.trim())
    .filter(Boolean)
  const index = rules.findIndex((rule) => /^iframe\[[^\]]*\]$/.test(rule))
  if (index >= 0) {
    const attributes = rules[index].slice(7, -1).split("|")
    if (!attributes.includes("sandbox")) {
      rules[index] = `iframe[${[...attributes, "sandbox"].filter(Boolean).join("|")}]`
    }
  } else {
    rules.push("iframe[src|title|width|height|class|style|loading|referrerpolicy|sandbox]")
  }

  return rules.join(",")
}
