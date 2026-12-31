/**
 * Reads the IRI of a resource from a route parameter. Only an IRI of the expected collection is accepted, so a
 * prepared link cannot make the page request another address or act on another type of resource.
 * @param {string|string[]|undefined} value
 * @param {string} collection Name of the API collection (e.g. "personal_files").
 * @returns {string|null}
 */
export function getResourceIri(value, collection) {
  const iri = String(value ?? "")

  return new RegExp(`^/api/${collection}/\\d+$`).test(iri) ? iri : null
}
