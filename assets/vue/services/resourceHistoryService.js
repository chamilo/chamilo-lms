import baseService from "./baseService"

const ENDPOINT = "/api/resource-history"

export default {
  /**
   * Resources with at least one saved version.
   *
   * @param {{cid: number, sid?: number, gid?: number}} context
   * @param {{page: number, itemsPerPage: number, tool?: string, allGroups?: number}} params
   * @returns {Promise<{items: Object[], totalItems: number, tools: string[]}>}
   */
  resources(context, params) {
    return baseService.get(ENDPOINT, { ...context, ...params })
  },

  /**
   * @param {{cid: number, sid?: number, gid?: number}} context
   * @param {number} nodeId
   * @param {{page: number, itemsPerPage: number}} params
   * @returns {Promise<{items: Object[], totalItems: number, title: string}>}
   */
  versions(context, nodeId, params) {
    return baseService.get(`${ENDPOINT}/resource/${nodeId}`, { ...context, ...params })
  },

  /**
   * Content of one version, together with the current content of its resource.
   *
   * @param {{cid: number, sid?: number, gid?: number}} context
   * @param {number} id
   * @returns {Promise<{id: number, title: string, fields: Object[], currentSha256: string}>}
   */
  view(context, id) {
    return baseService.get(`${ENDPOINT}/${id}`, context)
  },

  /**
   * @param {{cid: number, sid?: number, gid?: number}} context
   * @param {number} id
   * @param {string} currentSha256 Content the user saw: the restore is refused if it has changed since then.
   * @returns {Promise<{restored: boolean}>}
   */
  restore(context, id, currentSha256) {
    return baseService.post(`${ENDPOINT}/${id}/restore`, { currentSha256 }, {}, { params: context })
  },
}
