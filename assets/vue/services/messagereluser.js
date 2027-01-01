import makeService from "./api"
import baseService from "./baseService"

/**
 * @param {string} iri
 * @param {Object} params
 * @returns {Promise<Object>}
 */
async function update(iri, params) {
  return await baseService.patch(iri, params)
}

/**
 * @param {string} iri
 * @returns {Promise<void>}
 */
async function deleteMessageRelUser(iri) {
  await baseService.delete(iri)
}

export default makeService("message_rel_users", {
  update,
  deleteMessageRelUser,
})
