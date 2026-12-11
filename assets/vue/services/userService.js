import baseService from "./baseService"

/**
 * @param {string} userIri
 * @returns {Promise<Object>}
 */
async function find(userIri) {
  return await baseService.get(userIri)
}

/**
 * @param {number} userId
 * @param {Object} [params={}]
 * @returns {Promise<Object>}
 */
async function findById(userId, params = {}) {
  return await baseService.get(`/api/users/${userId}`, params)
}

/**
 * @param {number} userId
 * @returns {Promise<Object>}
 */
async function getSkills(userId) {
  return await baseService.get(`/api/users/${userId}/skills`)
}

/**
 * @param {Object} searchParams
 * @returns {Promise<{totalItems, items}>}
 */
async function findAll(searchParams) {
  return await baseService.getCollection("/api/users", searchParams)
}

async function findUsersForSessionAdmin(searchParams) {
  return await baseService.get("/admin/sessionadmin/users", searchParams)
}

/**
 * @param {string} term
 * @returns {Promise<{totalItems, items}>}
 */
async function findBySearchTerm(term) {
  return await baseService.getCollection("/api/users", { search: term })
}

/**
 * @param {number} accessUrlId
 * @param {Object} payload
 * @returns {Promise<Object>}
 */
async function createOnAccessUrl(accessUrlId, payload) {
  return baseService.post(`/api/access_urls/${accessUrlId}/user`, payload)
}

/**
 * Generates a temporary password for a learner, from the session admin registration page.
 * @param {number} userId
 * @returns {Promise<{code: string, expiresAt: string}>}
 */
async function generateTemporaryPassword(userId) {
  return baseService.post(`/admin/sessionadmin/users/${userId}/temp-password`)
}

export default {
  find,
  findById,
  getSkills,
  findAll,
  findUsersForSessionAdmin,
  findBySearchTerm,
  createOnAccessUrl,
  generateTemporaryPassword,
}
