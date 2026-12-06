import baseService from "./baseService"

const endpoint = (cid) => `/ai/course/${Number(cid)}/student-success`
const params = (cid, sid) => ({ cid: Number(cid), sid: Number(sid || 0) })

export default {
  entryStatus(cid, sid, studentView = false) {
    return baseService.get(`${endpoint(cid)}/entry-status`, { ...params(cid, sid), studentView: studentView ? 1 : 0 })
  },
  status(cid, sid) {
    return baseService.get(`${endpoint(cid)}/me/status`, params(cid, sid))
  },
  acceptNotice(cid, sid, noticeVersion) {
    return baseService.post(`${endpoint(cid)}/me/notice`, { noticeVersion }, {}, { params: params(cid, sid) })
  },
  analyse(cid, sid) {
    return baseService.post(`${endpoint(cid)}/me/analyses`, {}, {}, { params: params(cid, sid) })
  },
  history(cid, sid, page = 1) {
    return baseService.get(`${endpoint(cid)}/me/analyses`, { ...params(cid, sid), page })
  },
  remove(cid, sid, id = null) {
    const suffix = id === null ? "" : `/${Number(id)}`
    return baseService.delete(`${endpoint(cid)}/me/analyses${suffix}`, { params: params(cid, sid) })
  },
  prepare(cid, sid) {
    return baseService.post(`${endpoint(cid)}/prepare-course`, {}, {}, { params: params(cid, sid) })
  },
  teacherStatus(cid, sid) {
    return baseService.get(`${endpoint(cid)}/teacher-status`, params(cid, sid))
  },
  teacherHistory(cid, sid, userId, page = 1) {
    return baseService.get(`${endpoint(cid)}/learner-analyses`, { ...params(cid, sid), userId: Number(userId), page })
  },
  usage(params = {}) {
    return baseService.get("/ai/admin/student-success/learner-usage", params)
  },
}
