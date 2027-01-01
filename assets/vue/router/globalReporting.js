import { sessionReportingCrumbs } from "../utils/sessionReportingNavigation"

const sectionView = (section, title, extraProps = {}) => ({
  component: () => import("../views/globalReporting/GlobalReportingSectionView.vue"),
  props: { section, title, ...extraProps },
})
const adminView = (section) => ({
  component: () => import("../views/globalReporting/GlobalReportingAdminView.vue"),
  props: { section },
})

export default {
  path: "/reporting",
  name: "GlobalReporting",
  meta: {
    requiresAuth: true,
    showBreadcrumb: true,
    breadcrumb: "Reporting",
  },
  component: () => import("../components/layout/SimpleRouterViewLayout.vue"),
  redirect: { name: "GlobalReportingOverview" },
  children: [
    {
      path: "",
      name: "GlobalReportingOverview",
      meta: { breadcrumb: "Overview" },
      component: () => import("../views/globalReporting/GlobalReportingOverviewView.vue"),
    },
    {
      path: "my-progress",
      name: "GlobalReportingMyProgress",
      meta: { breadcrumb: "View my progress" },
      ...sectionView("my-progress", "View my progress"),
    },
    {
      path: "career-diagram",
      name: "GlobalReportingCareerDiagram",
      meta: {
        breadcrumb: "Diagram",
        breadcrumbParents: [{ label: "View my progress", route: { name: "GlobalReportingMyProgress" } }],
      },
      component: () => import("../views/admin/CareerDiagram.vue"),
      props: { student: true },
    },
    {
      path: "career-diagram/compact",
      name: "GlobalReportingCareerDiagramCompact",
      meta: { breadcrumb: "Diagram", showBreadcrumb: false, hideGlobalUi: true, emptyLayout: true },
      component: () => import("../views/admin/CareerDiagram.vue"),
      props: { student: true, compact: true },
    },
    {
      path: "learners",
      name: "GlobalReportingLearners",
      meta: { breadcrumb: "Learners" },
      ...sectionView("learners", "Learners"),
    },
    {
      path: "learners/:userId(\\d+)",
      name: "GlobalReportingLearnerDetail",
      meta: { breadcrumb: "Learner details", breadcrumbParents: (route) => sessionReportingCrumbs(route) },
      component: () => import("../views/globalReporting/GlobalReportingLearnerDetailView.vue"),
    },
    {
      path: "learners/:userId(\\d+)/activity-report",
      name: "GlobalReportingLearnerActivityReport",
      meta: { breadcrumb: "Access details", breadcrumbParents: (route) => sessionReportingCrumbs(route, true) },
      component: () => import("../views/globalReporting/GlobalReportingLearnerActivityReportView.vue"),
    },
    {
      path: "learners/:userId(\\d+)/attendances",
      name: "GlobalReportingLearnerAttendances",
      meta: { breadcrumb: "Attendances", breadcrumbParents: (route) => sessionReportingCrumbs(route, true) },
      component: () => import("../views/globalReporting/GlobalReportingLearnerAttendancesView.vue"),
    },
    {
      path: "learners/:userId(\\d+)/conversations/:contactId(\\d+)",
      name: "GlobalReportingLearnerConversation",
      meta: { breadcrumb: "Message tracking", breadcrumbParents: (route) => sessionReportingCrumbs(route, true) },
      component: () => import("../views/globalReporting/GlobalReportingLearnerConversationView.vue"),
    },
    {
      path: "learners/:userId(\\d+)/learning-paths/:lpId(\\d+)",
      name: "GlobalReportingLearnerLearningPath",
      meta: { breadcrumb: "Learnpath details", breadcrumbParents: (route) => sessionReportingCrumbs(route, true) },
      component: () => import("../views/globalReporting/GlobalReportingLearnerLearningPathView.vue"),
    },
    {
      path: "learners/:userId(\\d+)/courses/:courseId(\\d+)",
      name: "GlobalReportingLearnerCourseDetail",
      meta: {
        breadcrumb: "Learner details in course",
        breadcrumbParents: (route) => sessionReportingCrumbs(route, true),
      },
      component: () => import("../views/globalReporting/GlobalReportingLearnerCourseDetailView.vue"),
    },
    {
      path: "learners/:userId(\\d+)/courses/:courseId(\\d+)/access-details",
      name: "GlobalReportingLearnerAccessDetails",
      meta: {
        breadcrumb: "Access details",
        breadcrumbParents: (route) => sessionReportingCrumbs(route, true),
      },
      component: () => import("../views/globalReporting/GlobalReportingLearnerAccessDetailsView.vue"),
    },
    {
      path: "teachers",
      name: "GlobalReportingTeachers",
      meta: { breadcrumb: "Teachers" },
      ...sectionView("teachers", "Teachers"),
    },
    {
      path: "users",
      name: "GlobalReportingUsers",
      meta: { breadcrumb: "Users" },
      ...sectionView("users", "Users"),
    },
    {
      path: "courses",
      name: "GlobalReportingCourses",
      meta: { breadcrumb: "Courses" },
      ...sectionView("courses", "Courses"),
    },
    {
      path: "teacher-time",
      name: "GlobalReportingTeacherTime",
      meta: {
        requiresAuth: true,
        showBreadcrumb: true,
        breadcrumb: "Teachers time report by session",
        breadcrumbParents: [{ label: "Course sessions", route: { name: "GlobalReportingSessions" } }],
      },
      component: () => import("../views/globalReporting/TeacherTime.vue"),
      props: { bySession: true },
    },
    {
      path: "sessions",
      name: "GlobalReportingSessions",
      meta: { breadcrumb: "Course sessions" },
      // Same title as the server sends (GlobalReportingSectionQueryService::getSessions()).
      ...sectionView("sessions", "Your sessions"),
    },
    {
      path: "sessions/:sessionId(\\d+)/import-users",
      name: "GlobalReportingSessionUserImport",
      meta: {
        breadcrumb: "Import users list",
        breadcrumbParents: (route) => [
          { label: "Course sessions", route: { name: "GlobalReportingSessions" } },
          {
            label: "Courses",
            route: { name: "GlobalReportingCourses", query: { sessionId: route.params.sessionId } },
          },
        ],
      },
      component: () => import("../views/globalReporting/SessionUserImport.vue"),
    },
    {
      path: "admin",
      name: "GlobalReportingAdmin",
      meta: { breadcrumb: "Admin view" },
      ...adminView("admin-index"),
    },
    {
      path: "admin/trainers",
      name: "GlobalReportingAdminCoaches",
      meta: { breadcrumb: "Trainers Overview" },
      ...adminView("admin-coaches"),
    },
    {
      path: "admin/users",
      name: "GlobalReportingAdminUsers",
      meta: { breadcrumb: "User overview" },
      ...adminView("admin-users"),
    },
    {
      path: "admin/sessions",
      name: "GlobalReportingAdminSessions",
      meta: { breadcrumb: "Sessions overview" },
      ...adminView("admin-sessions"),
    },
    {
      path: "admin/courses",
      name: "GlobalReportingAdminCourses",
      meta: { breadcrumb: "Courses overview" },
      ...adminView("admin-courses"),
    },
    {
      path: "admin/accesses",
      name: "GlobalReportingAccessOverview",
      meta: { breadcrumb: "Accesses by user overview" },
      ...adminView("access-overview"),
    },
    {
      path: "exams",
      name: "GlobalReportingExams",
      meta: { breadcrumb: "Exam tracking" },
      component: () => import("../views/globalReporting/GlobalReportingTrackingView.vue"),
    },
    {
      path: "current-courses",
      name: "GlobalReportingCurrentCourses",
      meta: { breadcrumb: "Current courses report" },
      ...sectionView("current-courses", "Current courses report"),
    },
    {
      path: "session-certificates",
      name: "GlobalReportingSessionCertificates",
      meta: {
        breadcrumb: "Filter certificates in sessions",
        breadcrumbParents: [{ label: "Course sessions", route: { name: "GlobalReportingSessions" } }],
      },
      component: () => import("../views/globalReporting/SessionCertificates.vue"),
    },
    {
      path: "certificates",
      name: "GlobalReportingCertificates",
      meta: { breadcrumb: "See list of learner certificates" },
      component: () => import("../views/globalReporting/GlobalReportingCertificatesView.vue"),
    },
    {
      path: "admin/expired-certificates",
      name: "GlobalReportingExpiredCertificates",
      meta: {
        requiresAdmin: true,
        breadcrumb: "Expired certificates",
        breadcrumbParents: [{ label: "Administration", route: { name: "AdminIndex" } }],
      },
      component: () => import("../views/globalReporting/GlobalReportingCertificatesView.vue"),
      props: { section: "expired-certificates" },
    },
    {
      path: "company",
      name: "GlobalReportingCompany",
      meta: { breadcrumb: "Corporate report" },
      ...sectionView("company", "Corporate report"),
    },
    {
      path: "company/summary",
      name: "GlobalReportingCompanySummary",
      meta: { breadcrumb: "Corporate report, short version" },
      ...sectionView("company-summary", "Corporate report, short version"),
    },
    {
      path: "admin/learning-results",
      name: "GlobalReportingLearningResults",
      meta: { breadcrumb: "Learning paths exercises results list" },
      ...adminView("learning-results"),
    },
    {
      path: "admin/session-results",
      name: "GlobalReportingSessionResults",
      meta: { breadcrumb: "Results of learning paths exercises by session" },
      ...adminView("session-results"),
    },
    {
      path: "admin/exercise-categories",
      name: "GlobalReportingExerciseCategories",
      meta: { breadcrumb: "Exercise report by category for all sessions" },
      ...adminView("exercise-categories"),
    },
    {
      path: "admin/administrators",
      name: "GlobalReportingAdministrators",
      meta: { breadcrumb: "Administrators" },
      ...adminView("administrators"),
    },
    {
      path: "admin/surveys",
      name: "GlobalReportingSurveys",
      meta: { breadcrumb: "Surveys report" },
      ...adminView("surveys"),
    },
    {
      path: "admin/student-bosses",
      name: "GlobalReportingStudentBosses",
      meta: { breadcrumb: "Student's superior follow up" },
      ...adminView("student-bosses"),
    },
    {
      path: "admin/tutor-planning",
      name: "GlobalReportingTutorPlanning",
      meta: { breadcrumb: "General tutor planning" },
      ...adminView("tutor-planning"),
    },
    {
      path: "admin/question-stats",
      name: "GlobalReportingQuestionStats",
      meta: { breadcrumb: "Question stats" },
      ...adminView("question-stats"),
    },
    {
      path: "admin/question-stats-detail",
      name: "GlobalReportingQuestionStatsDetail",
      meta: { breadcrumb: "Detailed questions stats" },
      ...adminView("question-stats-detail"),
    },
    {
      path: "admin/organization",
      name: "GlobalReportingOrganization",
      meta: { breadcrumb: "User by organization" },
      ...adminView("organization"),
    },
    {
      path: "admin/learning-path-authors",
      name: "GlobalReportingLearningPathAuthors",
      meta: { breadcrumb: "Learning path by author" },
      ...adminView("learning-path-authors"),
    },
    {
      path: "admin/learning-path-item-authors",
      name: "GlobalReportingLearningPathItemAuthors",
      meta: { breadcrumb: "LP item by author" },
      ...adminView("learning-path-item-authors"),
    },
    {
      path: "admin/works-in-session",
      name: "GlobalReportingWorksInSession",
      meta: { breadcrumb: "Works in session report" },
      ...sectionView("works-in-session", "Works in session report"),
    },
  ],
}
