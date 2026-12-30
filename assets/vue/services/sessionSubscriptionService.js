import baseService from "./baseService"

const BASE = "/session-subscription-data"
const requestConfig = { skipCourseContext: true }
const CHUNK = 100

export const STATUS = {
  PENDING_BOSS: 1,
  PENDING_ADMIN: 2,
  REJECTED_BOSS: 3,
  REJECTED_ADMIN: 4,
  APPROVED: 5,
  CANCELLED: 6,
}

export default {
  /** What the catalogue needs to know about the sessions that have to be requested, keyed by session id. */
  async getStates(sessionIds) {
    const states = {}

    for (let start = 0; start < sessionIds.length; start += CHUNK) {
      const { sessions } = await baseService.get(
        `${BASE}/state`,
        { sessionIds: sessionIds.slice(start, start + CHUNK) },
        requestConfig,
      )
      Object.assign(states, sessions)
    }

    return states
  },

  create(sessionId, termsAccepted) {
    return baseService.post(`${BASE}/requests`, { sessionId, termsAccepted }, {}, requestConfig)
  },

  cancel(id) {
    return baseService.post(`${BASE}/requests/${id}/cancel`, {}, {}, requestConfig)
  },

  /** @param {"mine"|"approvals"|"queue"} list */
  list(list, params) {
    return baseService.get(`${BASE}/requests/${list}`, params, requestConfig)
  },

  decideAsBoss(id, approve, reason) {
    return baseService.post(`${BASE}/requests/${id}/boss-decision`, { approve, reason }, {}, requestConfig)
  },

  /** What the link sent to a student boss shows, without logging in. */
  getByLink({ id, params }) {
    return baseService.get(`/session-subscription-link-data/${id}`, params, requestConfig)
  },

  decideByLink({ id, params }, approve, reason) {
    return baseService.post(
      `/session-subscription-link-data/${id}`,
      { approve, reason },
      {},
      { ...requestConfig, params },
    )
  },

  decideAsAdmin(id, approve, reason) {
    return baseService.post(`${BASE}/requests/${id}/decision`, { approve, reason }, {}, requestConfig)
  },
}
