import baseService from "./baseService"

/**
 * @param {string} iri
 * @returns {Promise<Object>}
 */
async function find(iri) {
  return await baseService.get(iri)
}

/**
 * @param {Object} params
 * @returns {Promise<{totalItems: number, items: Object[]}>}
 */
async function findAll(params) {
  return await baseService.getCollection("/api/messages", params)
}

/**
 * @param {Object} message
 * @returns {Promise<Object>}
 */
async function create(message) {
  return await baseService.post("/api/messages", message)
}

async function countUnreadMessages(params) {
  params["exists[receivers.deletedAt]"] = false
  // Global topbar widget: must not be scoped to the current course.
  // The params go through axios, which sends an array filter as repeated "name[]" values.
  return await baseService.get("/api/messages", params, { skipCourseContext: true })
}

export const messageService = {
  find,
  findAll,
  create,
  countUnreadMessages,
}
