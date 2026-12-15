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

function exerciseRequestConfig(config = {}) {
  return {
    ...config,
  }
}


function getLegacyBasePath() {
  if (typeof window === "undefined") {
    return ""
  }

  const pathname = window.location?.pathname || ""
  const markers = ["/resources/", "/courses/", "/search/", "/main/"]

  for (const marker of markers) {
    const markerPosition = pathname.indexOf(marker)

    if (markerPosition > 0) {
      return pathname.substring(0, markerPosition)
    }
  }

  return ""
}

function buildLegacyExerciseAjaxUrl(params = {}, action = "browser_test") {
  const query = new URLSearchParams()

  query.set("a", action)

  for (const [key, value] of Object.entries(cleanParams(params))) {
    if (["cid", "sid", "gid"].includes(key)) {
      query.set(key, String(value))
    }
  }

  return `${getLegacyBasePath()}/main/inc/ajax/exercise.ajax.php?${query.toString()}`
}

function buildBrowserCheckBody(params = {}, exerciseId, sleep = false) {
  const body = new URLSearchParams()

  body.set("exe_id", "1")
  body.set("exerciseId", String(exerciseId || 0))
  body.set("learnpath_id", String(params.learnpath_id || params.lp_id || 0))
  body.set("learnpath_item_id", String(params.learnpath_item_id || params.lp_item_id || 0))
  body.set("learnpath_item_view_id", String(params.learnpath_item_view_id || 0))
  body.set("reminder", "0")
  body.set("type", "simple")
  body.set("question_id", "23")
  body.set("choice[23]", "45")

  if (sleep) {
    body.set("sleep", "1")
  }

  return body
}

export default {
  async getExerciseList(params = {}) {
    return await baseService.get("/api/exercise/list", cleanParams(params), exerciseRequestConfig())
  },

  async saveExerciseListAction(payload = {}, params = {}) {
    const queryString = buildQueryString(params)

    return await baseService.post(`/api/exercise/list/action${queryString}`, payload, {}, exerciseRequestConfig())
  },

  async getExerciseOverview(params = {}, exerciseId, config = {}) {
    return await baseService.get(`/api/exercise/overview/${exerciseId}`, cleanParams(params), {
      ...exerciseRequestConfig(),
      ...config,
    })
  },

  async checkExerciseBrowser(params = {}, exerciseId, sleep = false) {
    const response = await fetch(buildLegacyExerciseAjaxUrl(params), {
      method: "POST",
      credentials: "same-origin",
      headers: {
        "Content-Type": "application/x-www-form-urlencoded; charset=UTF-8",
        "X-Requested-With": "XMLHttpRequest",
      },
      body: buildBrowserCheckBody(params, exerciseId, sleep),
    })

    if (!response.ok) {
      return false
    }

    return (await response.text()).trim() === "ok"
  },

  async getCalculatedSample(params = {}, intervals, decimals, count = 100) {
    const body = new URLSearchParams()

    body.set("intervals", String(intervals ?? ""))
    body.set("decimals", String(decimals ?? 0))
    body.set("count", String(count))

    const response = await fetch(buildLegacyExerciseAjaxUrl(params, "calculated_question_sample"), {
      method: "POST",
      credentials: "same-origin",
      headers: {
        "Content-Type": "application/x-www-form-urlencoded; charset=UTF-8",
        "X-Requested-With": "XMLHttpRequest",
      },
      body,
    })

    if (!response.ok) {
      return []
    }

    return await response.json()
  },

  async getCalculatedFormulaResult(params = {}, formula, toleranceValue, toleranceType, digitNumber) {
    const body = new URLSearchParams()

    body.set("formula", String(formula ?? ""))
    body.set("toleranceValue", String(toleranceValue ?? 0))
    body.set("toleranceType", String(toleranceType ?? "digit"))
    body.set("digitNumber", String(digitNumber ?? 0))

    const response = await fetch(buildLegacyExerciseAjaxUrl(params, "calculated_question_result"), {
      method: "POST",
      credentials: "same-origin",
      headers: {
        "Content-Type": "application/x-www-form-urlencoded; charset=UTF-8",
        "X-Requested-With": "XMLHttpRequest",
      },
      body,
    })

    if (!response.ok) {
      return ["error", "error", "error"]
    }

    return await response.json()
  },

  async getExerciseCategories(categoryType, params = {}) {
    return await baseService.get(`/api/exercise/categories/${categoryType}`, cleanParams(params), exerciseRequestConfig())
  },

  async saveExerciseCategoryAction(categoryType, payload = {}, params = {}) {
    const queryString = buildQueryString(params)

    return await baseService.post(
      `/api/exercise/categories/${categoryType}/action${queryString}`,
      payload,
      {},
      exerciseRequestConfig(),
    )
  },

  async getExerciseConfiguration(params = {}, exerciseId = null) {
    const endpoint = exerciseId ? `/api/exercise/configuration/${exerciseId}` : "/api/exercise/configuration"

    return await baseService.get(endpoint, cleanParams(params), exerciseRequestConfig())
  },


  async getExerciseQuestions(params = {}, exerciseId) {
    return await baseService.get(`/api/exercise/questions/${exerciseId}`, cleanParams(params), exerciseRequestConfig())
  },

  async getExerciseGlobalQuestionTypes(params = {}) {
    return await baseService.get('/api/exercise/questions/global', cleanParams(params), exerciseRequestConfig())
  },

  async getExerciseRuntime(params = {}, exerciseId) {
    return await baseService.get(`/api/exercise/runtime/${exerciseId}`, cleanParams(params), exerciseRequestConfig())
  },

  async saveExerciseUserIdentifier(value, params = {}, exerciseId) {
    const queryString = buildQueryString(params)

    return await baseService.post(
      `/api/exercise/overview/${exerciseId}/user-identifier${queryString}`,
      { value },
      {},
      exerciseRequestConfig(),
    )
  },

  async startExerciseAttempt(payload = {}, params = {}, exerciseId) {
    const queryString = buildQueryString(params)

    return await baseService.post(
      `/api/exercise/runtime/${exerciseId}/attempt${queryString}`,
      payload,
      {},
      exerciseRequestConfig(),
    )
  },

  async saveExerciseRuntimeAnswer(payload = {}, params = {}, exerciseId, attemptId) {
    const queryString = buildQueryString(params)

    return await baseService.post(
      `/api/exercise/runtime/${exerciseId}/attempt/${attemptId}/answer${queryString}`,
      payload,
      {},
      exerciseRequestConfig(),
    )
  },

  async reportExerciseQuestionFeedback(payload = {}, params = {}, exerciseId, attemptId, questionId) {
    const queryString = buildQueryString(params)

    return await baseService.post(
      `/api/exercise/runtime/${exerciseId}/attempt/${attemptId}/question/${questionId}/feedback-report${queryString}`,
      payload,
      {},
      exerciseRequestConfig(),
    )
  },

  async getExerciseQuestionFeedbackReports(params = {}, questionId) {
    return await baseService.get(
      `/api/exercise/questions/${questionId}/feedback-reports`,
      cleanParams(params),
      exerciseRequestConfig(),
    )
  },


  async uploadExerciseRuntimeAnswer(formData, params = {}, exerciseId, attemptId) {
    const queryString = buildQueryString(params)

    return await baseService.postForm(
      `/api/exercise/runtime/${exerciseId}/attempt/${attemptId}/upload-answer${queryString}`,
      formData,
      exerciseRequestConfig(),
    )
  },

  async finishExerciseRuntimeAttempt(payload = {}, params = {}, exerciseId, attemptId) {
    const queryString = buildQueryString(params)

    return await baseService.post(
      `/api/exercise/runtime/${exerciseId}/attempt/${attemptId}/finish${queryString}`,
      payload,
      {},
      exerciseRequestConfig(),
    )
  },

  async getExerciseRuntimeResult(params = {}, exerciseId, attemptId) {
    return await baseService.get(
      `/api/exercise/runtime/${exerciseId}/attempt/${attemptId}/result`,
      cleanParams(params),
      exerciseRequestConfig(),
    )
  },

  async getExerciseRuntimeReport(params = {}, exerciseId) {
    return await baseService.get(
      `/api/exercise/runtime/${exerciseId}/attempts`,
      cleanParams(params),
      exerciseRequestConfig(),
    )
  },

  async runExerciseRuntimeReportBulkAction(payload = {}, params = {}, exerciseId) {
    const queryString = buildQueryString(params)

    return await baseService.post(
      `/api/exercise/runtime/${exerciseId}/attempts/action${queryString}`,
      payload,
      {},
      exerciseRequestConfig(),
    )
  },

  async getExerciseQuestionStats(params = {}, exerciseId) {
    return await baseService.get(
      `/api/exercise/runtime/${exerciseId}/question-stats`,
      cleanParams(params),
      exerciseRequestConfig(),
    )
  },

  async getExerciseReportByQuestion(params = {}, exerciseId) {
    return await baseService.get(
      `/api/exercise/runtime/${exerciseId}/report-by-question`,
      cleanParams(params),
      exerciseRequestConfig(),
    )
  },

  async getExerciseLiveResults(params = {}, exerciseId) {
    return await baseService.get(
      `/api/exercise/runtime/${exerciseId}/live-results`,
      cleanParams(params),
      exerciseRequestConfig(),
    )
  },

  async getExerciseAttemptRecycleBin(params = {}, exerciseId) {
    return await baseService.get(
      `/api/exercise/runtime/${exerciseId}/recycle-bin`,
      cleanParams(params),
      exerciseRequestConfig(),
    )
  },

  async restoreExerciseAttempt(params = {}, exerciseId, archiveId) {
    const queryString = buildQueryString(params)

    return await baseService.post(
      `/api/exercise/runtime/${exerciseId}/recycle-bin/${archiveId}/restore${queryString}`,
      {},
      {},
      exerciseRequestConfig(),
    )
  },

  async deleteExerciseRuntimeAttempt(payload = {}, params = {}, exerciseId, attemptId) {
    const queryString = buildQueryString(params)

    return await baseService.post(
      `/api/exercise/runtime/${exerciseId}/attempt/${attemptId}/delete${queryString}`,
      payload,
      {},
      exerciseRequestConfig(),
    )
  },

  async closeExerciseRuntimeAttempt(payload = {}, params = {}, exerciseId, attemptId) {
    const queryString = buildQueryString(params)

    return await baseService.post(
      `/api/exercise/runtime/${exerciseId}/attempt/${attemptId}/close${queryString}`,
      payload,
      {},
      exerciseRequestConfig(),
    )
  },

  async recalculateExerciseRuntimeAttempt(payload = {}, params = {}, exerciseId, attemptId) {
    const queryString = buildQueryString(params)

    return await baseService.post(
      `/api/exercise/runtime/${exerciseId}/attempt/${attemptId}/recalculate${queryString}`,
      payload,
      {},
      exerciseRequestConfig(),
    )
  },

  async emailExerciseRuntimeAttempt(payload = {}, params = {}, exerciseId, attemptId) {
    const queryString = buildQueryString(params)

    return await baseService.post(
      `/api/exercise/runtime/${exerciseId}/attempt/${attemptId}/email${queryString}`,
      payload,
      {},
      exerciseRequestConfig(),
    )
  },

  async emailExerciseRuntimeReportAttempts(payload = {}, params = {}, exerciseId) {
    const queryString = buildQueryString(params)

    return await baseService.post(
      `/api/exercise/runtime/${exerciseId}/attempts/email${queryString}`,
      payload,
      {},
      exerciseRequestConfig(),
    )
  },

  buildExerciseRuntimeAttemptPdfUrl(params = {}, exerciseId, attemptId) {
    return `/api/exercise/runtime/${exerciseId}/attempt/${attemptId}/pdf${buildQueryString(params)}`
  },

  async saveExerciseRuntimeCorrection(payload = {}, params = {}, exerciseId, attemptId) {
    const queryString = buildQueryString(params)

    return await baseService.post(
      `/api/exercise/runtime/${exerciseId}/attempt/${attemptId}/correction${queryString}`,
      payload,
      {},
      exerciseRequestConfig(),
    )
  },

  async saveExerciseRuntimeCorrectionAudio(formData, params = {}, exerciseId, attemptId) {
    const queryString = buildQueryString(params)

    return await baseService.postForm(
      `/api/exercise/runtime/${exerciseId}/attempt/${attemptId}/correction-audio${queryString}`,
      formData,
      exerciseRequestConfig(),
    )
  },

  async getExerciseRuntimeQuestionGrading(params = {}, exerciseId) {
    return await baseService.get(
      `/api/exercise/runtime/${exerciseId}/question-grading`,
      cleanParams(params),
      exerciseRequestConfig(),
    )
  },

  async saveExerciseRuntimeQuestionScore(payload = {}, params = {}, exerciseId, attemptId) {
    const queryString = buildQueryString(params)

    return await baseService.post(
      `/api/exercise/runtime/${exerciseId}/attempt/${attemptId}/question-score${queryString}`,
      payload,
      {},
      exerciseRequestConfig(),
    )
  },

  async getExerciseGlobalQuestionEditor(params = {}, questionType = null) {
    const queryParams = { ...params }

    if (questionType !== null && questionType !== undefined) {
      queryParams.type = questionType
    }

    const endpoint = questionType !== null && questionType !== undefined
      ? '/api/exercise/questions/global/editor'
      : `/api/exercise/questions/global/editor/${params.questionId}`

    delete queryParams.questionId

    return await baseService.get(endpoint, cleanParams(queryParams), exerciseRequestConfig())
  },

  async saveExerciseGlobalQuestion(payload, params = {}, questionId = null) {
    const queryString = buildQueryString(params)
    const endpoint = questionId
      ? `/api/exercise/questions/global/editor/${questionId}${queryString}`
      : `/api/exercise/questions/global/editor${queryString}`

    return await baseService.post(endpoint, payload, {}, exerciseRequestConfig())
  },

  async getExerciseQuestionEditor(params = {}, exerciseId, questionId = null, questionType = null) {
    const queryParams = { ...params }

    if (questionType !== null && questionType !== undefined) {
      queryParams.type = questionType
    }

    const endpoint = questionId
      ? `/api/exercise/questions/${exerciseId}/editor/${questionId}`
      : `/api/exercise/questions/${exerciseId}/editor`

    return await baseService.get(endpoint, cleanParams(queryParams), exerciseRequestConfig())
  },

  async saveExerciseQuestion(payload, params = {}, exerciseId, questionId = null) {
    const queryString = buildQueryString(params)
    const endpoint = questionId
      ? `/api/exercise/questions/${exerciseId}/editor/${questionId}${queryString}`
      : `/api/exercise/questions/${exerciseId}/editor${queryString}`

    return await baseService.post(endpoint, payload, {}, exerciseRequestConfig())
  },

  async saveExerciseQuestionAction(payload, params = {}, exerciseId) {
    const queryString = buildQueryString(params)

    return await baseService.post(
      `/api/exercise/questions/${exerciseId}/action${queryString}`,
      payload,
      {},
      exerciseRequestConfig(),
    )
  },

  async attachExerciseToLearningPath(payload = {}, params = {}, exerciseId) {
    const queryString = buildQueryString(params)

    return await baseService.post(
      `/api/exercise/questions/${exerciseId}/learning-path-item${queryString}`,
      payload,
      {},
      exerciseRequestConfig(),
    )
  },

  async getExerciseQuestionBank(params = {}, exerciseId = null) {
    const endpoint = exerciseId ? `/api/exercise/questions/${exerciseId}/bank` : '/api/exercise/questions/bank'

    return await baseService.get(endpoint, cleanParams(params), exerciseRequestConfig())
  },

  async saveExerciseQuestionBankAction(payload, params = {}, exerciseId = null) {
    const queryString = buildQueryString(params)
    const endpoint = exerciseId
      ? `/api/exercise/questions/${exerciseId}/bank/action${queryString}`
      : `/api/exercise/questions/bank/action${queryString}`

    return await baseService.post(endpoint, payload, {}, exerciseRequestConfig())
  },

  async getExerciseAiAikenGenerator(params = {}) {
    return await baseService.get("/api/exercise/ai-aiken-generator", cleanParams(params), exerciseRequestConfig())
  },

  async generateExerciseAikenFromTopic(payload = {}) {
    return await baseService.post("/ai/generate_aiken", payload, {}, exerciseRequestConfig())
  },

  async generateExerciseAikenFromDocument(payload = {}) {
    return await baseService.post("/ai/generate_aiken_from_document", payload, {}, exerciseRequestConfig())
  },

  async getExerciseQuestionImport(importType, params = {}) {
    return await baseService.get(`/api/exercise/import/${importType}`, cleanParams(params), exerciseRequestConfig())
  },

  async importExerciseQuestions(importType, formData, params = {}) {
    const queryString = buildQueryString(params)

    return await baseService.postForm(`/api/exercise/import/${importType}${queryString}`, formData, exerciseRequestConfig())
  },

  async getExercisePendingAttempts(params = {}) {
    return await baseService.get('/api/exercise/pending-attempts', cleanParams(params), exerciseRequestConfig())
  },

  buildExercisePendingAttemptsCsvUrl(params = {}) {
    return `/api/exercise/pending-attempts/export.csv${buildQueryString(params)}`
  },

  async getExerciseGlobalReport(params = {}) {
    return await baseService.get('/api/exercise/global-report', cleanParams(params), exerciseRequestConfig())
  },

  buildExerciseGlobalReportCsvUrl(params = {}) {
    return `/api/exercise/global-report/export.csv${buildQueryString(params)}`
  },

  async saveExerciseConfiguration(payload, params = {}, exerciseId = null) {
    const queryString = buildQueryString(params)

    if (exerciseId) {
      return await baseService.patch(
        `/api/exercise/configuration/${exerciseId}${queryString}`,
        payload,
        exerciseRequestConfig(),
      )
    }

    return await baseService.post(`/api/exercise/configuration${queryString}`, payload, {}, exerciseRequestConfig())
  },
}
