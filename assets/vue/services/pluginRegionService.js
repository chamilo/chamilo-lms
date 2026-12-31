import baseService from "./baseService"

export default {
  /**
   * Fetches the blocks rendered in a plugin region.
   * @param {string} region
   * @param {{params?: Object, signal?: AbortSignal}} [options={}]
   * @returns {Promise<Object>}
   */
  async getRegion(region, { params = {}, signal } = {}) {
    const response = await baseService.getRaw(`/plugin-regions/${region}`, {
      params,
      signal,
    })

    return response.data
  },

  /**
   * Fetches the blocks of several plugin regions in one request.
   * @param {string[]} regions
   * @param {{params?: Object}} [options={}]
   * @returns {Promise<Object<string, Array>>} the blocks of each region
   */
  async getRegions(regions, { params = {} } = {}) {
    const response = await baseService.getRaw("/plugin-regions", {
      params: { ...params, regions },
    })

    return response.data?.regions || {}
  },
}
