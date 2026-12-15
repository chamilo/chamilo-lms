import baseService from "./baseService"

function cleanParams(params = {}) {
  const query = {}

  for (const [key, value] of Object.entries(params)) {
    if (value !== undefined && value !== null && String(value) !== "") {
      query[key] = value
    }
  }

  return query
}

function buildQueryString(params = {}) {
  const query = new URLSearchParams()

  for (const [key, value] of Object.entries(cleanParams(params))) {
    query.set(key, String(value))
  }

  const queryString = query.toString()

  return queryString ? `?${queryString}` : ""
}

function surveyRequestConfig(config = {}) {
  const { headers = {}, ...restConfig } = config

  return {
    skipCourseContext: true,
    ...restConfig,
    headers: { ...headers },
  }
}

export default {
  async getSurveyList(params = {}) {
    return await baseService.get("/api/survey/list", cleanParams(params), surveyRequestConfig())
  },

  async getPendingSurveys(params = {}) {
    return await baseService.get("/api/survey/pending", cleanParams(params), surveyRequestConfig())
  },

  async getSurveyConfiguration(params = {}, surveyId = null) {
    const endpoint = surveyId ? `/api/survey/configuration/${surveyId}` : "/api/survey/configuration"

    return await baseService.get(endpoint, cleanParams(params), surveyRequestConfig())
  },

  async saveSurveyConfiguration(payload, params = {}, surveyId = null) {
    const queryString = buildQueryString(params)

    if (surveyId) {
      return await baseService.patch(
        `/api/survey/configuration/${surveyId}${queryString}`,
        payload,
        surveyRequestConfig(),
      )
    }

    return await baseService.post(
      `/api/survey/configuration${queryString}`,
      payload,
      {},
      surveyRequestConfig(),
    )
  },

  async createTrainingSatisfactionSurvey(payload = {}, params = {}) {
    const queryString = buildQueryString(params)

    return await baseService.post(
      `/api/survey/templates/training-satisfaction${queryString}`,
      payload,
      {},
      surveyRequestConfig(),
    )
  },

  async getSurveyMeeting(params = {}, surveyId = null) {
    const endpoint = surveyId ? `/api/survey/meeting/${surveyId}` : "/api/survey/meeting"

    return await baseService.get(endpoint, cleanParams(params), surveyRequestConfig())
  },

  async saveSurveyMeeting(payload, params = {}, surveyId = null) {
    const queryString = buildQueryString(params)

    if (surveyId) {
      return await baseService.patch(
        `/api/survey/meeting/${surveyId}${queryString}`,
        payload,
        surveyRequestConfig(),
      )
    }

    return await baseService.post(
      `/api/survey/meeting${queryString}`,
      payload,
      {},
      surveyRequestConfig(),
    )
  },

  async submitSurveyMeetingAnswer(payload, params = {}, surveyId) {
    const queryString = buildQueryString(params)

    return await baseService.post(
      `/api/survey/meeting/${surveyId}/answer${queryString}`,
      payload,
      {},
      surveyRequestConfig(),
    )
  },

  async getPersonalityCategories(params = {}, surveyId) {
    return await baseService.get(`/api/survey/personality/${surveyId}/categories`, cleanParams(params), surveyRequestConfig())
  },

  async addPersonalityCategory(params = {}, surveyId, label) {
    return await baseService.post(
      `/api/survey/personality/${surveyId}/categories${buildQueryString(params)}`,
      { label },
      {},
      surveyRequestConfig(),
    )
  },

  async deletePersonalityCategory(params = {}, surveyId, categoryId) {
    return await baseService.delete(
      `/api/survey/personality/${surveyId}/categories/${categoryId}${buildQueryString(params)}`,
      surveyRequestConfig(),
    )
  },

  async getSurveyQuestions(params = {}, surveyId) {
    return await baseService.get(`/api/survey/questions/${surveyId}`, cleanParams(params), surveyRequestConfig())
  },

  async saveSurveyQuestion(payload, params = {}, surveyId, questionId = null) {
    const queryString = buildQueryString(params)

    if (questionId) {
      return await baseService.patch(
        `/api/survey/questions/${surveyId}/${questionId}${queryString}`,
        payload,
        surveyRequestConfig(),
      )
    }

    return await baseService.post(
      `/api/survey/questions/${surveyId}${queryString}`,
      payload,
      {},
      surveyRequestConfig(),
    )
  },

  async deleteSurveyQuestion(params = {}, surveyId, questionId) {
    const queryString = buildQueryString(params)

    return await baseService.delete(
      `/api/survey/questions/${surveyId}/${questionId}${queryString}`,
      surveyRequestConfig(),
    )
  },

  async moveSurveyQuestion(params = {}, surveyId, questionId, direction) {
    const queryString = buildQueryString(params)

    return await baseService.post(`/api/survey/questions/${surveyId}/${questionId}/move${queryString}`, {
      direction,
    }, {}, surveyRequestConfig())
  },

  async copySurveyQuestion(params = {}, surveyId, questionId) {
    const queryString = buildQueryString(params)

    return await baseService.post(`/api/survey/questions/${surveyId}/${questionId}/copy${queryString}`, {}, {}, surveyRequestConfig())
  },

  async getSurveyAnswer(params = {}, surveyId) {
    return await baseService.get(`/api/survey/answer/${surveyId}`, cleanParams(params), surveyRequestConfig())
  },

  async submitSurveyAnswer(payload, params = {}, surveyId) {
    const queryString = buildQueryString(params)

    return await baseService.post(
      `/api/survey/answer/${surveyId}${queryString}`,
      payload,
      {},
      surveyRequestConfig(),
    )
  },

  async getSurveyInvitations(params = {}, surveyId) {
    return await baseService.get(`/api/survey/invitations/${surveyId}`, cleanParams(params), surveyRequestConfig())
  },

  async publishSurveyInvitations(payload, params = {}, surveyId) {
    const queryString = buildQueryString(params)

    return await baseService.post(
      `/api/survey/invitations/${surveyId}/publish${queryString}`,
      payload,
      {},
      surveyRequestConfig(),
    )
  },

  async runSurveyAction(params = {}, surveyId, action) {
    const queryString = buildQueryString(params)

    return await baseService.post(`/api/survey/actions/${surveyId}/${action}${queryString}`, {}, {}, surveyRequestConfig())
  },

  async runSurveyBulkDelete(params = {}, surveyIds = []) {
    const queryString = buildQueryString(params)

    return await baseService.post(`/api/survey/actions/bulk-delete${queryString}`, {
      surveyIds,
    }, {}, surveyRequestConfig())
  },

  async getSurveyCopy(params = {}, surveyId) {
    return await baseService.get(`/api/survey/actions/${surveyId}/copy`, cleanParams(params), surveyRequestConfig())
  },

  async copySurveyToTarget(payload, params = {}, surveyId) {
    const queryString = buildQueryString(params)

    return await baseService.post(
      `/api/survey/actions/${surveyId}/copy${queryString}`,
      payload,
      {},
      surveyRequestConfig(),
    )
  },

  async getSurveyReporting(params = {}, surveyId) {
    return await baseService.get(`/api/survey/reporting/${surveyId}`, cleanParams(params), surveyRequestConfig())
  },

  buildSurveyReportingCsvUrl(params = {}, surveyId) {
    return `/api/survey/reporting/${surveyId}/export.csv${buildQueryString(params)}`
  },

  buildSurveyReportingCompactCsvUrl(params = {}, surveyId) {
    return `/api/survey/reporting/${surveyId}/export.csv${buildQueryString({ ...params, compact: 1 })}`
  },

  buildSurveyReportingXlsxUrl(params = {}, surveyId) {
    return `/api/survey/reporting/${surveyId}/export.xlsx${buildQueryString(params)}`
  },

  buildSurveyReportingByClassMultiXlsxUrl(params = {}, surveyIds = []) {
    const query = new URLSearchParams(buildQueryString(params).replace(/^\?/, ""))

    for (const surveyId of surveyIds) {
      query.append("ids[]", String(surveyId))
    }

    return `/api/survey/reporting/export-by-class.xlsx?${query.toString()}`
  },

  buildSurveyReportingByClassXlsxUrl(params = {}, surveyId) {
    return `/api/survey/reporting/${surveyId}/export-by-class.xlsx${buildQueryString(params)}`
  },

  buildSurveyReportingZipUrl(params = {}, surveyId) {
    return `/api/survey/reporting/${surveyId}/export.zip${buildQueryString(params)}`
  },
}
