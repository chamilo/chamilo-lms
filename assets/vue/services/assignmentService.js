import makeService from "./api"
import { getCourseContext } from "../utils/courseContext"
import baseService from "./baseService"

function buildCidParams() {
  const { cid, sid, gid } = getCourseContext()

  return {
    cid,
    ...(sid ? { sid } : {}),
    ...(gid ? { gid } : {}),
  }
}

function extractId(idOrIri) {
  if (typeof idOrIri === "number") return idOrIri
  if (typeof idOrIri === "string") return Number(String(idOrIri).split("/").pop())
  return Number(idOrIri?.iid ?? idOrIri?.id ?? 0)
}

async function updatePublication(idOrIri, payload) {
  const id = extractId(idOrIri)

  return baseService.patch(`/api/c_assignments/${id}`, payload, { params: buildCidParams() })
}

async function findBaseCourseAssignments() {
  return baseService.get(`/assignments/base-course`, buildCidParams())
}

async function duplicateToSession(assignmentId) {
  return baseService.post(`/assignments/${assignmentId}/duplicate-to-session`, {}, {}, { params: buildCidParams() })
}

/**
 * Work submitted in every course the user corrects (no course context): the "Pending assignments" page.
 */
async function findPendingSubmissions(params = {}) {
  return baseService.get(`/assignments/pending-data`, params)
}

async function findStudentAssignments() {
  return baseService.get(`/assignments/student`, buildCidParams())
}

async function getAssignmentMetadata(assignmentId, cid, sid = 0, gid = 0) {
  return baseService.get(`/api/c_assignments/${assignmentId}`, {
    cid,
    ...(sid && { sid }),
    ...(gid && { gid }),
  })
}

async function getAssignmentDetail({ assignmentId, page = 1, itemsPerPage = 10, order = {} }) {
  const params = {
    ...buildCidParams(),
    page,
    itemsPerPage,
    ...Object.fromEntries(Object.entries(order).map(([key, val]) => [`order[${key}]`, val])),
  }

  return baseService.get(`/assignments/${assignmentId}/submissions`, params)
}

async function getAssignmentDetailForTeacher({ assignmentId, page = 1, itemsPerPage = 10, order = {}, userId = null }) {
  const params = {
    ...buildCidParams(),
    page,
    itemsPerPage,
    ...(userId != null ? { userId } : {}),
    ...Object.fromEntries(Object.entries(order).map(([key, val]) => [`order[${key}]`, val])),
  }

  return baseService.get(`/assignments/${assignmentId}/submissions/teacher`, params)
}

async function getAssignmentSubmissionGroupsForTeacher({ assignmentId, page = 1, itemsPerPage = 20, order = {} }) {
  return baseService.get(`/assignments/${assignmentId}/submissions/teacher/groups`, {
    ...buildCidParams(),
    page,
    itemsPerPage,
    ...Object.fromEntries(Object.entries(order).map(([key, value]) => [`order[${key}]`, value])),
  })
}

async function uploadStudentAssignment(formData, queryParams) {
  return baseService.post(`/api/c_assignments/upload?${queryParams}`, formData)
}

async function getSubmissionHtmlPreview(submissionId) {
  return baseService.get(`/assignments/submissions/${submissionId}/html-preview`, buildCidParams())
}

async function getStudentProgress(queryParams = {}) {
  return baseService.get(`/assignments/progress`, { ...buildCidParams(), ...queryParams })
}

async function deleteAssignmentSubmission(submissionId) {
  await baseService.delete(`/assignments/submissions/${submissionId}`, { params: buildCidParams() })
}

async function updateSubmissionVisibility(assignmentId, submissionId, resourceLinkId, visibility) {
  return baseService.patch(
    `/assignments/${assignmentId}/submissions/${submissionId}/visibility`,
    { resourceLinkId, visibility },
    { params: buildCidParams() },
  )
}

async function updateSubmission(id, data) {
  await baseService.patch(`/assignments/submissions/${id}/edit`, data, {
    headers: { "Content-Type": "application/json" },
    params: buildCidParams(),
  })
}

/** The extra fields that the form of an assignment offers, with its values. */
async function getExtraFieldOptions(assignmentId = 0) {
  return baseService.get(`/assignments/extra-field-options`, {
    ...buildCidParams(),
    ...(assignmentId ? { assignment: assignmentId } : {}),
  })
}

/** The extra fields that the page of an assignment shows. */
async function getExtraFields(assignmentId) {
  return baseService.get(`/assignments/${assignmentId}/extra-fields`, buildCidParams())
}

/** A document of the assignment as the starting point of a submission: a title, and the text when it has one. */
async function getTemplate(assignmentId, documentId) {
  return baseService.get(`/assignments/${assignmentId}/templates/${documentId}`, buildCidParams())
}

/** The files of the extra fields, once the assignment is saved. */
async function saveExtraFiles(assignmentId, files) {
  if (!Object.keys(files).length) return
  const formData = new FormData()
  Object.entries(files).forEach(([key, value]) => formData.append(key, value))
  await baseService.post(`/assignments/${assignmentId}/extra-files`, formData, {}, { params: buildCidParams() })
}

/** What the other learners handed in for an assignment, when the course shows it to everybody. */
async function getSubmissionsOfOthers(assignmentId, params) {
  return baseService.get(`/assignments/${assignmentId}/submissions/others`, { ...buildCidParams(), ...params })
}

/** What a learner handed in, in all the assignments of the course or session. */
async function getLearnerSubmissions(userId) {
  return baseService.get(`/assignments/learners/${userId}`, buildCidParams())
}

/** @returns {string} Address of a download of a learner: `export.pdf` or `files.zip`. */
function getLearnerDownloadUrl(userId, file) {
  return `/assignments/learners/${userId}/${file}?${new URLSearchParams(buildCidParams())}`
}

function getSubmissionDownloadUrl(submissionId) {
  return `/assignments/submissions/${submissionId}/download?${new URLSearchParams(buildCidParams())}`
}

async function deleteLearnerSubmissions(userId) {
  return baseService.delete(`/assignments/learners/${userId}/submissions`, { params: buildCidParams() })
}

/** Skills that the form of an assignment offers: `options` is null when they are disabled. */
async function getSkillOptions(assignmentId = 0) {
  return baseService.get("/assignments/skill-options", { ...buildCidParams(), assignment: assignmentId })
}

/** Skills linked to the assignment of a submission and scores of the score model of the course. */
async function getCorrectionOptions(submissionId) {
  return baseService.get(`/assignments/submissions/${submissionId}/correction-options`, buildCidParams())
}

async function setSubmissionSkill(submissionId, skillId, acquired) {
  return baseService.put(
    `/assignments/submissions/${submissionId}/skills/${skillId}`,
    { acquired },
    { params: buildCidParams() },
  )
}

async function deleteCorrection(submissionId) {
  await baseService.delete(`/assignments/submissions/${submissionId}/correction`, { params: buildCidParams() })
}

async function uploadComment(submissionId, parentResourceNodeId, formData, sendMail = false) {
  formData.set("submissionId", String(submissionId))
  formData.set("parentResourceNodeId", String(parentResourceNodeId))
  formData.set("filetype", "file")
  formData.set("sendMail", sendMail ? "1" : "0")

  return baseService.post(`/api/c_assignment_comments/upload`, formData, {}, { params: buildCidParams() })
}

async function loadComments(submissionId) {
  const { items } = await baseService.getCollection(`/api/c_assignment_comments`, {
    "publication.iid": submissionId,
    ...buildCidParams(),
  })

  return items || []
}

async function deleteComment(commentIid) {
  await baseService.delete(`/api/c_assignment_comments/${commentIid}`, { params: buildCidParams() })
}

async function moveSubmission(submissionId, newAssignmentId) {
  return baseService.patch(
    `/assignments/submissions/${submissionId}/move`,
    { newAssignmentId },
    {
      headers: { "Content-Type": "application/json" },
      params: buildCidParams(),
    },
  )
}

async function getUnsubmittedUsers(assignmentId) {
  const { items } = await baseService.getCollection(`/assignments/${assignmentId}/unsubmitted-users`, buildCidParams())

  return items
}

async function sendEmailToUnsubmitted(assignmentId, queryParams = {}, userIds = null) {
  const params = { ...buildCidParams(), ...queryParams }
  const payload = userIds === null ? {} : { userIds }

  return baseService.post(`/assignments/${assignmentId}/unsubmitted-users/email`, payload, {}, { params })
}

async function deleteAllCorrections(assignmentId, cid, sid = 0) {
  const params = { ...buildCidParams(), cid, ...(sid && { sid }) }

  await baseService.delete(`/assignments/${assignmentId}/corrections/delete`, { params })
}

async function getAssignmentPdfExportOptions(assignmentId, cid, sid = 0, gid = 0) {
  const params = { ...buildCidParams(), cid, ...(sid && { sid }), ...(gid && { gid }) }

  return baseService.get(`/assignments/${assignmentId}/export/pdf/options`, params)
}

async function exportAssignmentPdf(assignmentId, cid, sid = 0, gid = 0, includeTeacherOnlyComments = false) {
  const params = { ...buildCidParams(), cid, ...(sid && { sid }), ...(gid && { gid }) }
  if (includeTeacherOnlyComments) {
    params.includeTeacherOnlyComments = 1
  }

  const response = await baseService.getRaw(`/assignments/${assignmentId}/export/pdf`, {
    params,
    responseType: "blob",
  })

  return response.data
}

async function downloadAssignments(assignmentId) {
  const response = await baseService.getRaw(`/assignments/${assignmentId}/download-package`, {
    params: buildCidParams(),
    responseType: "blob",
  })

  return response.data
}

async function uploadCorrectionsPackage(assignmentId, file) {
  const formData = new FormData()
  formData.append("file", file)

  return baseService.post(
    `/assignments/${assignmentId}/upload-corrections-package`,
    formData,
    {},
    {
      params: buildCidParams(),
    },
  )
}

async function updateScore(iid, qualification) {
  return baseService.patch(`/api/c_assignments/${iid}`, { qualification }, { params: buildCidParams() })
}

async function aiGradeSubmission(submissionId, payload = {}) {
  return baseService.post(
    `/assignments/submissions/${submissionId}/ai-grade`,
    payload,
    {},
    {
      params: buildCidParams(),
    },
  )
}

async function getAiTextProviders() {
  return baseService.get("/assignments/ai/text-providers")
}

async function getAiTaskGraderDefaultPrompt(submissionId, params = {}) {
  return baseService.get(`/assignments/submissions/${submissionId}/ai-task-grader-default-prompt`, params)
}

async function aiTaskGrade(submissionId, payload) {
  return baseService.post(`/assignments/submissions/${submissionId}/ai-task-grade`, payload)
}

async function getAiTaskGradeCapabilities(submissionId) {
  return baseService.get(`/assignments/submissions/${submissionId}/ai-task-grade-capabilities`)
}

/** Fetches a single publication by id, with optional query params. */
async function getPublication(publicationId, params = {}) {
  return baseService.get(`/api/c_assignments/${publicationId}`, params)
}

/** Creates a publication (assignment). */
/** Whether the current teacher follows the assignment (gets e-mailed about learners' comments). */
async function getFollowStatus(assignmentId) {
  return baseService.get(`/assignments/${assignmentId}/follow`, buildCidParams())
}

async function followAssignment(assignmentId) {
  return baseService.post(`/assignments/${assignmentId}/follow`, {}, {}, { params: buildCidParams() })
}

async function unfollowAssignment(assignmentId) {
  return baseService.delete(`/assignments/${assignmentId}/follow`, { params: buildCidParams() })
}

async function createPublication(payload) {
  return baseService.post(`/api/c_assignments`, payload)
}

/** Lists publication-user relations (collection endpoint). */
async function getRelUsers(params) {
  return baseService.getCollection(`/api/c_assignment_rel_users`, params)
}

/** Links a user to a publication. */
async function addRelUser(payload) {
  return baseService.post(`/api/c_assignment_rel_users`, payload)
}

/** Removes a publication-user relation. */
async function removeRelUser(relId) {
  return baseService.delete(`/api/c_assignment_rel_users/${relId}`)
}

/** Lists publication-document relations (collection endpoint). */
async function getRelDocuments(params) {
  return baseService.getCollection(`/api/c_assignment_rel_documents`, params)
}

/** Links a document to a publication. */
async function addRelDocument(payload, params = {}) {
  return baseService.post(`/api/c_assignment_rel_documents`, payload, {}, { params })
}

/** Removes a publication-document relation. */
async function removeRelDocument(relId, params = {}) {
  return baseService.delete(`/api/c_assignment_rel_documents/${relId}`, { params })
}

/** Uploads a teacher correction file for a submission. */
async function uploadCorrection(formData, { parentResourceNodeId, submissionId } = {}) {
  // The correction action reads these values from the multipart request body.
  formData.set("submissionId", String(submissionId))
  formData.set("parentResourceNodeId", String(parentResourceNodeId))
  formData.set("filetype", "file")

  return baseService.post(
    `/api/c_assignment_corrections/upload`,
    formData,
    {},
    { params: { parentResourceNodeId, submissionId, filetype: "file" } },
  )
}

export default {
  ...makeService("c_assignments"),
  findStudentAssignments,
  findPendingSubmissions,
  findBaseCourseAssignments,
  duplicateToSession,
  getAssignmentMetadata,
  getAssignmentDetail,
  getAssignmentDetailForTeacher,
  getAssignmentSubmissionGroupsForTeacher,
  uploadStudentAssignment,
  getSubmissionHtmlPreview,
  getStudentProgress,
  deleteAssignmentSubmission,
  updateSubmission,
  updateSubmissionVisibility,
  getTemplate,
  getExtraFieldOptions,
  getExtraFields,
  saveExtraFiles,
  getSubmissionsOfOthers,
  getLearnerSubmissions,
  getLearnerDownloadUrl,
  getSubmissionDownloadUrl,
  deleteLearnerSubmissions,
  getSkillOptions,
  getCorrectionOptions,
  setSubmissionSkill,
  deleteCorrection,
  uploadComment,
  loadComments,
  deleteComment,
  moveSubmission,
  getUnsubmittedUsers,
  sendEmailToUnsubmitted,
  deleteAllCorrections,
  getAssignmentPdfExportOptions,
  exportAssignmentPdf,
  downloadAssignments,
  uploadCorrectionsPackage,
  updateScore,
  updatePublication,
  aiGradeSubmission,
  getAiTextProviders,
  getAiTaskGraderDefaultPrompt,
  aiTaskGrade,
  getAiTaskGradeCapabilities,
  getPublication,
  createPublication,
  getFollowStatus,
  followAssignment,
  unfollowAssignment,
  getRelUsers,
  addRelUser,
  removeRelUser,
  getRelDocuments,
  addRelDocument,
  removeRelDocument,
  uploadCorrection,
}
