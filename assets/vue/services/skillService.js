import baseService from "./baseService"

/**
 * @returns {Promise<Array>}
 */
export async function getSkillTree() {
  const data = await baseService.get("/api/skills/tree")

  if (Array.isArray(data)) {
    return data
  }

  return data?.["hydra:member"] || data?.member || []
}

/**
 * @param {Object} searchParams
 * @returns {Promise<{totalItems, items}>}
 */
export async function findAll(searchParams) {
  return await baseService.getCollection("/api/skills", searchParams)
}

/**
 * @param {number} skillId
 * @returns {Promise<Object>}
 */
export async function getSkillDetail(skillId) {
  return await baseService.get(`/skill/${skillId}/detail-data`)
}

/**
 * @param {number} userId
 * @param {number|null} skillId
 * @returns {Promise<Object>}
 */
export async function getAssignmentContext(userId, skillId = null) {
  const params = skillId ? { skillId } : {}
  return await baseService.get(`/api/skill-assignment/${userId}`, params)
}

/**
 * @param {number} userId
 * @param {Object} payload
 * @returns {Promise<Object>}
 */
export async function updateAssignment(userId, payload) {
  return await baseService.post(`/api/skill-assignment/${userId}`, payload)
}

/**
 * Skills of the user, or of the learners that a student boss or an HR manager follows.
 *
 * @param {{learner: number|null, course: number|null, skill: number|null}} filters
 * @returns {Promise<Object>}
 */
export async function getMySkills(filters) {
  const params = Object.fromEntries(Object.entries(filters).filter(([, value]) => value))

  return await baseService.get("/skill/my-skills-data", params)
}

/**
 * One issued badge, or all those of a skill that a user has.
 *
 * @param {{issueId?: string, skillId?: string, userId?: string}} params
 * @returns {Promise<Object>}
 */
export async function getIssuedBadges({ issueId, skillId, userId }) {
  return await baseService.get(issueId ? `/badge/${issueId}/data` : `/badge/${skillId}/user/${userId}/data`)
}

/**
 * @param {number} issueId
 * @param {number} level
 * @returns {Promise<Object>}
 */
export async function setBadgeLevel(issueId, level) {
  return await baseService.post(`/badge/${issueId}/level`, { level })
}

/**
 * @param {number} issueId
 * @param {string} text
 * @param {number|null} value from 1 to 10
 * @returns {Promise<Object>}
 */
export async function addBadgeComment(issueId, text, value) {
  return await baseService.post(`/badge/${issueId}/comment`, { text, value })
}
