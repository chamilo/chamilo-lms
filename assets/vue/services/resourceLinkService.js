import baseService from "./baseService"

export default {
  /**
   * @param {Object} params
   * @returns {Promise<Object>}
   */
  async create(params) {
    return await baseService.post("/api/resource_links", params)
  },

  /**
   * @param {string} iri
   * @returns {Promise<void>}
   */
  async deleteLink(iri) {
    await baseService.delete(iri)
  },
}
