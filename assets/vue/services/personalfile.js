import makeService from "./api"
import baseService from "./baseService"

export default makeService("personal_files", {
  /**
   * @param {string} iri
   * @param {Object} [params]
   * @returns {Promise<Object>}
   */
  async findByIri(iri, params = {}) {
    return baseService.get(iri, params)
  },

  /**
   * Lists the files of the current user, or the files shared with them when params.shared is 1.
   * @param {Object} [params]
   * @returns {Promise<{totalItems: number, items: Object[]}>}
   */
  async list(params = {}) {
    return baseService.getCollection("/api/personal_files", params)
  },

  /**
   * @param {string} iri
   * @param {Object} params
   * @returns {Promise<Object>}
   */
  async updateFile(iri, params) {
    return baseService.put(iri, params)
  },

  /**
   * @param {string} iri
   * @returns {Promise<void>}
   */
  async deleteFile(iri) {
    return baseService.delete(iri)
  },
})
