import baseService from "./baseService"

let dashboardPromise = null

function cleanParams(params = {}) {
  return Object.fromEntries(
    Object.entries(params).filter(([, value]) => value !== undefined && value !== null && String(value) !== ""),
  )
}

export default {
  async getDashboard(force = false) {
    if (!dashboardPromise || force) {
      dashboardPromise = baseService.get("/api/global-reporting/dashboard")
    }

    try {
      return await dashboardPromise
    } catch (error) {
      dashboardPromise = null
      throw error
    }
  },

  // Cheap redirect-only check, used by the router guard so navigation to /reporting
  // isn't blocked on the full dashboard's expensive metrics queries.
  async getLanding() {
    return await baseService.get("/api/global-reporting/landing")
  },

  clearDashboardCache() {
    dashboardPromise = null
  },

  async getSection(section, params = {}) {
    return await baseService.get("/api/global-reporting/report", cleanParams({ section, ...params }))
  },

  async searchStudentBossLearners(keyword) {
    return await baseService.get("/global-reporting/student-bosses/learners-data", { q: keyword })
  },

  async addLearnerToStudentBoss(bossId, learnerId) {
    return await baseService.post(`/global-reporting/student-bosses/${bossId}/learners`, { learnerId })
  },

  async sendLearnerMessage(userId, subject, content) {
    return await baseService.post(`/global-reporting/learners/${userId}/messages`, { subject, content })
  },

  async deleteLearnerMessage(userId, messageId) {
    return await baseService.delete(`/global-reporting/learners/${userId}/messages/${messageId}`)
  },

  /**
   * Subscribes a learner to, or unsubscribes them from, courses of one of their sessions.
   *
   * @param {number} userId
   * @param {number} sessionId
   * @param {number[]} courseIds
   * @param {"subscribe"|"unsubscribe"} action
   * @returns {Promise<{updated: number}>}
   */
  async updateLearnerSessionCourses(userId, sessionId, courseIds, action) {
    return await baseService.post(`/global-reporting/learners/${userId}/session-courses`, {
      sessionId,
      courseIds,
      action,
    })
  },

  /**
   * The learner and the dates that the form of their activity report proposes.
   *
   * @param {number|string} userId
   * @param {{cid?: string, sid?: string}} scope
   * @returns {Promise<{user: string, from: string, to: string}>}
   */
  async getLearnerActivityReport(userId, scope) {
    return await baseService.get(`/api/global-reporting/learners/${userId}/activity-report`, cleanParams(scope))
  },

  getLearnerActivityReportUrl(userId, params) {
    return `/api/global-reporting/learners/${userId}/activity-report.pdf?${new URLSearchParams(cleanParams(params))}`
  },

  /**
   * @param {number|string} userId
   * @param {{from?: string, to?: string}} period Dates and times as "YYYY-MM-DD HH:mm"
   * @returns {Promise<{user: string, from: string, to: string, items: Array}>}
   */
  async getLearnerAttendances(userId, period) {
    return await baseService.get(`/api/global-reporting/learners/${userId}/attendances`, cleanParams(period))
  },

  /**
   * The messages between a learner and another user.
   *
   * @param {number|string} userId
   * @param {number|string} contactId
   * @param {{sid?: string}} params
   * @returns {Promise<{user: string, contact: string, messages: Array}>}
   */
  async getLearnerConversation(userId, contactId, params) {
    return await baseService.get(
      `/api/global-reporting/learners/${userId}/conversations/${contactId}`,
      cleanParams(params),
    )
  },

  /**
   * The attempts of a learner in a learning path of a course.
   *
   * @param {number|string} userId
   * @param {number|string} lpId
   * @param {{courseId: string, sessionId?: string}} params
   * @returns {Promise<Object>} The report of LpReporting, with the detail of this learner only
   */
  async getLearnerLearningPath(userId, lpId, params) {
    return await baseService.get(`/api/global-reporting/learners/${userId}/learning-paths/${lpId}`, cleanParams(params))
  },

  /**
   * Adds the time that an assignment is worth to the time of a learner in the course, or removes it.
   *
   * @param {number|string} userId
   * @param {number} assignmentId
   * @param {{action: "add"|"remove", courseId: number, sessionId: number}} payload
   * @returns {Promise<{updated: boolean}>}
   */
  async changeLearnerWorkTime(userId, assignmentId, payload) {
    return await baseService.post(
      `/api/global-reporting/learners/${userId}/assignments/${assignmentId}/work-time`,
      payload,
    )
  },

  /**
   * Generates again the general certificate of a learner.
   *
   * @param {number|string} userId
   * @returns {Promise<Blob>}
   */
  async generateLearnerCertificate(userId) {
    return await baseService.post(
      `/api/global-reporting/learners/${userId}/certificate`,
      {},
      {},
      { responseType: "blob" },
    )
  },

  async downloadSection(section, format, params = {}) {
    return await baseService.getRaw(`/api/global-reporting/export/${section}.${format}`, {
      params: cleanParams(params),
      responseType: "blob",
    })
  },
}
