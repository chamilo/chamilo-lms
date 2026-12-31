import makeService from "./api"
import baseService from "./baseService"

export default makeService("c_calendar_events", {
  /**
   * @param {string} iri
   * @returns {Promise<Object>}
   */
  async findEvent(iri) {
    return baseService.get(iri)
  },

  /**
   * @param {string} iri
   * @returns {Promise<void>}
   */
  async deleteEvent(iri) {
    return baseService.delete(iri)
  },
})
