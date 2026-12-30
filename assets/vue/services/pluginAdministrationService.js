import baseService from "./baseService"

const endpoint = "/admin/plugin-administration-data"
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }

export default {
  list() {
    return baseService.get(endpoint, context, config)
  },
  saveRegions(changes) {
    return baseService.post(`${endpoint}/regions`, { changes }, {}, { ...config, params: context })
  },
  runAction(name, action) {
    // The legacy adapter provides the runtime required by plugin-owned hooks.
    return baseService.post(
      "/main/inc/ajax/plugin.ajax.php",
      new URLSearchParams({ a: action, plugin: name }),
      {},
      { ...config, params: context, timeout: 120000 },
    )
  },
}
