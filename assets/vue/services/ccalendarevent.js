import makeService from "./api"
import baseService from "./baseService"
import { normalize } from "../utils/hydra"

export default makeService("c_calendar_events", {
  /**
   * @param {string} iri
   * @returns {Promise<Object>}
   */
  async findEvent(iri) {
    return baseService.get(iri)
  },

  /**
   * @param {Object} params
   * @returns {Promise<Object>}
   */
  async createEvent(params) {
    return baseService.post("/api/c_calendar_events", params)
  },

  /**
   * @param {string} iri
   * @param {Object} params The nested resources are sent as IRIs.
   * @returns {Promise<Object>}
   */
  async updateEvent(iri, params) {
    return baseService.put(iri, normalize(params))
  },

  /**
   * @param {string} iri
   * @returns {Promise<void>}
   */
  async deleteEvent(iri) {
    return baseService.delete(iri)
  },
})
