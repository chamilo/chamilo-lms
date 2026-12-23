import baseService from "./baseService"

const ENDPOINT = "/api/document-history"

export default {
  /**
   * Documents with at least one saved version.
   *
   * @param {{cid: number, sid?: number, gid?: number}} context
   * @param {{page: number, itemsPerPage: number}} params
   * @returns {Promise<{items: Object[], totalItems: number}>}
   */
  documents(context, params) {
    return baseService.get(ENDPOINT, { ...context, ...params })
  },

  /**
   * @param {{cid: number, sid?: number, gid?: number}} context
   * @param {number} documentId
   * @param {{page: number, itemsPerPage: number}} params
   * @returns {Promise<{items: Object[], totalItems: number, title: string}>}
   */
  versions(context, documentId, params) {
    return baseService.get(`${ENDPOINT}/document/${documentId}`, { ...context, ...params })
  },

  /**
   * Content of one version, together with the current content of its document.
   *
   * @param {{cid: number, sid?: number, gid?: number}} context
   * @param {number} id
   * @returns {Promise<{id: number, title: string, content: string, currentContent: string, currentSha256: string}>}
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
