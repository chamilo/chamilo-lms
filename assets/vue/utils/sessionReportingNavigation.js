// The overview session is the navigation origin, not a reporting filter or an authorization grant.
function positiveId(value) {
  if (typeof value !== "string" || !/^\d+$/.test(value)) return undefined

  const id = Number(value)
  return Number.isSafeInteger(id) && id > 0 ? String(id) : undefined
}

export function sessionReportingQuery(query) {
  const id = positiveId(query.returnOverviewSessionId)
  return query.returnTo === "admin-session-overview" && id
    ? { returnTo: "admin-session-overview", returnOverviewSessionId: id }
    : {}
}

export function sessionOverviewRoute(query) {
  const origin = sessionReportingQuery(query)
  return origin.returnOverviewSessionId
    ? { name: "AdminSessionOverview", query: { id_session: origin.returnOverviewSessionId } }
    : null
}

export function sessionReportingCrumbs(route, includeLearner = false) {
  const overview = sessionOverviewRoute(route.query)
  if (!overview) return []

  const crumbs = [
    { label: "Administration", route: { name: "AdminIndex" } },
    { label: "Sessions management", route: { name: "AdminSessionsSection" } },
    { label: "Session list", route: { name: "AdminSessionList" } },
    { label: "Session overview", route: overview },
  ]
  if (includeLearner) {
    const userId = positiveId(route.params.userId)
    if (!userId) return []

    crumbs.push({
      label: "Learner details",
      route: {
        name: "GlobalReportingLearnerDetail",
        params: { userId },
        query: sessionReportingQuery(route.query),
      },
    })
  }
  return crumbs
}

// A nested course report uses its own course/session; the overview remains a separate return target.
export function sessionLearnerCourseRoute(query, userId, courseId, sessionId) {
  const origin = sessionReportingQuery({
    returnTo: "admin-session-overview",
    returnOverviewSessionId: query.returnOverviewSessionId,
  })
  const learner = positiveId(userId)
  const course = positiveId(courseId)
  if (!origin.returnOverviewSessionId || !learner || !course) return null

  return {
    name: "GlobalReportingLearnerCourseDetail",
    params: { userId: learner, courseId: course },
    query: { ...origin, sid: positiveId(sessionId) || "0" },
  }
}

// A page of a learner goes back to their report, or to the one of the course (courseId, sessionId) where it was opened.
export function learnerReportRoute(route) {
  const { courseId: course, sessionId, ...query } = route.query
  const courseId = positiveId(course)
  const { userId } = route.params

  return courseId
    ? { name: "GlobalReportingLearnerCourseDetail", params: { userId, courseId }, query: { ...query, sid: sessionId } }
    : { name: "GlobalReportingLearnerDetail", params: { userId }, query }
}
