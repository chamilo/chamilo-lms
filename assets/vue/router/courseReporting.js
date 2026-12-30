import { sessionLearnerCourseRoute, sessionReportingCrumbs } from "../utils/sessionReportingNavigation"

const sectionView = (section, title) => ({
  component: () => import("../views/courseReporting/CourseReportingSectionView.vue"),
  props: { section, title },
})

export default {
  path: "/resources/course-reporting/",
  meta: {
    requiresAuth: true,
    requiresCourseContext: true,
    showBreadcrumb: true,
    tool: "tracking",
    breadcrumb: "Reporting",
    breadcrumbParents: (route) => {
      if (
        route.name === "CourseReportingLearnerDetail" &&
        route.query.returnTo === "global-reporting-learner-course-detail"
      ) {
        const target = sessionLearnerCourseRoute(route.query, route.params.userId, route.query.cid, route.query.sid)
        if (target) {
          return [...sessionReportingCrumbs(target, true), { label: "Learner details in course", route: target }]
        }
      }
      return route.query.returnTo === "admin-session-overview" &&
        /^\d+$/.test(String(route.query.sid)) &&
        Number(route.query.sid) > 0
        ? [
            { label: "Administration", route: { name: "AdminIndex" } },
            { label: "Sessions management", route: { name: "AdminSessionsSection" } },
            { label: "Session list", route: { name: "AdminSessionList" } },
            {
              label: "Session overview",
              route: { name: "AdminSessionOverview", query: { id_session: String(route.query.sid) } },
            },
            {
              label: "Reporting",
              route: {
                name: "CourseReportingLearners",
                query: {
                  cid: route.query.cid,
                  sid: route.query.sid,
                  gid: route.query.gid,
                  returnTo: "admin-session-overview",
                },
              },
            },
          ]
        : []
    },
  },
  name: "courseReporting",
  component: () => import("../components/layout/SimpleRouterViewLayout.vue"),
  redirect: { name: "CourseReportingLearners" },
  children: [
    {
      name: "CourseReportingLearners",
      path: "",
      meta: { breadcrumb: "Report on learners" },
      component: () => import("../views/courseReporting/CourseReportingLearnersView.vue"),
    },
    {
      name: "CourseReportingLearnerDetail",
      path: "learners/:userId",
      meta: { breadcrumb: "Course tracking details" },
      component: () => import("../views/courseReporting/CourseReportingLearnerDetailView.vue"),
    },
    {
      name: "CourseReportingLearnerCourseDetail",
      path: "learners/:userId(\\d+)/course-details",
      meta: { breadcrumb: "Learner details in course" },
      component: () => import("../views/globalReporting/GlobalReportingLearnerCourseDetailView.vue"),
    },
    {
      name: "CourseReportingLearnerAccessDetails",
      path: "learners/:userId(\\d+)/access-details",
      meta: { breadcrumb: "Access details" },
      component: () => import("../views/globalReporting/GlobalReportingLearnerAccessDetailsView.vue"),
    },
    {
      name: "CourseReportingActivity",
      path: "activity",
      meta: { breadcrumb: "Course activity statistics" },
      ...sectionView("activity", "Course activity statistics"),
    },
    {
      name: "CourseReportingGroups",
      path: "groups",
      meta: { breadcrumb: "Group reporting" },
      ...sectionView("groups", "Group report"),
    },
    {
      name: "CourseReportingResources",
      path: "resources",
      meta: { breadcrumb: "Report on resources" },
      ...sectionView("resources", "Resource report"),
    },
    {
      name: "CourseReportingTools",
      path: "course",
      meta: { breadcrumb: "Course report" },
      ...sectionView("tools", "Course report"),
    },
    {
      name: "CourseReportingExams",
      path: "exams",
      meta: { breadcrumb: "Exam tracking" },
      ...sectionView("exams", "Test report"),
    },
    {
      name: "CourseReportingAudit",
      path: "audit",
      meta: { breadcrumb: "Audit report" },
      ...sectionView("audit", "Audit report"),
    },
    {
      name: "CourseReportingLearningPaths",
      path: "learning-paths",
      meta: { breadcrumb: "Learning paths generic stats" },
      ...sectionView("learning-paths", "Learning path report"),
    },
    {
      name: "CourseReportingTotalTime",
      path: "total-time",
      meta: { breadcrumb: "Total time" },
      ...sectionView("total-time", "Total time"),
    },
    {
      name: "CourseReportingSession",
      path: "session",
      meta: { breadcrumb: "Session report" },
      ...sectionView("session", "Session report"),
    },
    {
      name: "CourseReportingMessages",
      path: "messages",
      meta: { breadcrumb: "Message report" },
      ...sectionView("messages", "Message report"),
    },
  ],
}
