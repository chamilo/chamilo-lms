/**
 * Return the path (with its query and hash) of an address of this site, or an empty string for anything else.
 *
 * Use it before a navigation to an address that comes from the URL or from stored data. The address is parsed
 * because the browser does not read it as it is written: a check on its first characters is not enough.
 *
 * @param {unknown} value A path that starts with "/"; an absolute URL is refused, even one of this site.
 * @returns {string}
 */
export function toLocalPath(value) {
  if (typeof value !== "string" || !value.startsWith("/")) {
    return ""
  }

  try {
    const url = new URL(value, window.location.origin)

    if (url.origin !== window.location.origin) {
      return ""
    }

    // A path that still starts with "//" would be read as the address of another site.
    return url.pathname.replace(/^\/+/, "/") + url.search + url.hash
  } catch {
    return ""
  }
}
