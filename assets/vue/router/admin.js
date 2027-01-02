import courseCategoryRoutes from "./coursecategory"
import { activeReportLabelKey } from "../utils/statisticsReports"
import { useSecurityStore } from "../store/securityStore"

// Fixed breadcrumb ancestors, shared by the pages that hang from a list page.
// Labels are translation keys; the breadcrumb component translates them.
const adminCrumb = { label: "Administration", route: { name: "AdminIndex" } }
// Keep these route declarations literal so the breadcrumb-route checker can evaluate them.
// Section page content and icons are configured separately in utils/adminSections.js.
const sectionDefinitions = {
  users: { name: "AdminUsersSection", path: "users", title: "User management", allowSessionAdmin: true },
  courses: { name: "AdminCoursesSection", path: "courses", title: "Course management" },
  sessions: { name: "AdminSessionsSection", path: "sessions", title: "Sessions management", allowSessionAdmin: true },
  platform: { name: "AdminPlatformSection", path: "platform", title: "Platform management" },
  tracking: { name: "AdminAnalyticsSection", path: "analytics", title: "Analytics" },
  gradebook: { name: "AdminAssessmentsSection", path: "assessments", title: "Assessments" },
  skills: { name: "AdminSkillsSection", path: "skills", title: "Skills" },
  settings: { name: "AdminSystemSection", path: "system", title: "System" },
  rooms: { name: "AdminRoomsSection", path: "rooms", title: "Rooms" },
  security: { name: "AdminSecuritySection", path: "security", title: "Security" },
  data_privacy: { name: "AdminPrivacySection", path: "privacy", title: "Personal data protection" },
  plugins: { name: "AdminPluginsSection", path: "plugins", title: "Plugins" },
  health_check: { name: "AdminHealthCheckSection", path: "health-check", title: "Health check" },
  chamilo: { name: "AdminChamiloSection", path: "chamilo", title: "Chamilo.org" },
}

const sectionCrumbs = (section) => [
  adminCrumb,
  { label: sectionDefinitions[section].title, route: { name: sectionDefinitions[section].name } },
]

// Question managers and session admins can access a few tools but not their admin-only blocks.
const adminOnlyCrumbs = (section) => () => (useSecurityStore().isAdmin ? sectionCrumbs(section) : [adminCrumb])

// The list of the types of items is only for global administrators.
const extraFieldCrumbs = () => [
  ...sectionCrumbs("platform"),
  ...(useSecurityStore().isGranted("ROLE_GLOBAL_ADMIN")
    ? [{ label: "Extra fields", route: { name: "AdminExtraFieldDirectory" } }]
    : []),
]

const sectionRoutes = Object.entries(sectionDefinitions).map(([section, config]) => ({
  name: config.name,
  path: config.path,
  meta: {
    requiresAdmin: true,
    ...(config.allowSessionAdmin ? { requiresSessionAdmin: true } : {}),
    showBreadcrumb: true,
    breadcrumb: config.title,
    breadcrumbParents: [adminCrumb],
  },
  component: () => import("../views/admin/AdminSection.vue"),
  props: { section },
}))
const sessionOverviewCrumbs = (route) => [
  ...sectionCrumbs("sessions"),
  { label: "Session list", route: { name: "AdminSessionList" } },
  { label: "Session overview", route: { name: "AdminSessionOverview", query: { id_session: route.query.id_session } } },
]
const sessionCourseCrumbs = (route) => [
  ...sessionOverviewCrumbs(route),
  ...(route.query.from === "course-list" ||
  (route.query.from === "course-users" && route.query.parent === "course-list")
    ? [
        {
          label: "Courses in this session",
          route: { name: "AdminSessionCourseList", query: { id_session: route.query.id_session } },
        },
      ]
    : []),
]
const sessionCourseEnrollmentCrumbs = (route) => [
  ...sessionCourseCrumbs(route),
  ...(route.query.from === "course-users"
    ? [
        {
          label: "Users",
          route: {
            name: "AdminSessionCourseUsers",
            query: {
              id_session: route.query.id_session,
              course_id: route.query.course_id,
              from: route.query.parent === "course-list" ? "course-list" : undefined,
            },
          },
        },
      ]
    : []),
]
const sessionCategoryCrumbs = [
  ...sectionCrumbs("sessions"),
  { label: "Session list", route: { name: "AdminSessionList" } },
]
const sessionCategoryFormCrumbs = [
  ...sessionCategoryCrumbs,
  { label: "Sessions categories list", route: { name: "AdminSessionCategoryList" } },
]
const classesCrumbs = [...sectionCrumbs("users"), { label: "Classes", route: { name: "AdminUsergroupList" } }]
const surveyTemplateCrumbs = [
  ...sectionCrumbs("platform"),
  { label: "Survey templates", route: { name: "SurveyTemplateList" } },
]
const supportBotCrumbs = [...sectionCrumbs("tracking"), { label: "Support bot", route: { name: "SupportBotTreeList" } }]
const termsCrumbs = [
  ...sectionCrumbs("platform"),
  { label: "Terms and conditions", route: { name: "TermsConditionsList" } },
]
const multiUrlCrumbs = [...sectionCrumbs("platform"), { label: "Multi URLs", route: { name: "AdminMultiUrlList" } }]
const accessUrlCrumbs = [
  ...multiUrlCrumbs,
  { label: "Multiple access URL / Branding", route: { name: "AccessUrlManage" } },
]

export default {
  path: "/admin",
  name: "admin",
  meta: { requiresAuth: true, showBreadcrumb: false, breadcrumb: "Administration" },
  component: () => import("../components/admin/AdminLayout.vue"),
  children: [
    {
      path: "",
      name: "AdminIndex",
      meta: { requiresAdmin: true, requiresSessionAdmin: true, showBreadcrumb: false },
      component: () => import("../views/admin/AdminIndex.vue"),
    },
    ...sectionRoutes,
    {
      name: "AdminTeacherTime",
      path: "teacher-time",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Teachers time report",
        breadcrumbParents: sectionCrumbs("tracking"),
      },
      component: () => import("../views/globalReporting/TeacherTime.vue"),
    },
    {
      name: "AdminReportsCatalog",
      path: "reports-catalog",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Reports catalog",
        breadcrumbParents: sectionCrumbs("tracking"),
      },
      component: () => import("../views/admin/ReportsCatalog.vue"),
    },
    {
      name: "AdminStudentLinkingRequests",
      path: "student-linking-requests",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Student linking requests",
        breadcrumbParents: sectionCrumbs("users"),
      },
      component: () => import("../views/admin/StudentLinkingRequests.vue"),
    },
    {
      name: "AdminGradebooks",
      path: "gradebooks",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        gradebookMode: "list",
        breadcrumb: "Gradebooks",
        breadcrumbParents: sectionCrumbs("gradebook"),
      },
      component: () => import("../views/admin/AdminGradebooks.vue"),
    },
    {
      name: "AdminGradebookAdd",
      path: "gradebooks/add",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        gradebookMode: "add",
        breadcrumb: "Add",
        breadcrumbParents: [...sectionCrumbs("gradebook"), { label: "Gradebooks", route: { name: "AdminGradebooks" } }],
      },
      component: () => import("../views/admin/AdminGradebooks.vue"),
    },
    {
      name: "AdminGradebookEdit",
      path: "gradebooks/:id(\\d+)/edit",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        gradebookMode: "edit",
        breadcrumb: "Edit",
        breadcrumbParents: [...sectionCrumbs("gradebook"), { label: "Gradebooks", route: { name: "AdminGradebooks" } }],
      },
      component: () => import("../views/admin/AdminGradebooks.vue"),
    },
    {
      name: "AdminGradebookDetail",
      path: "gradebooks/:id(\\d+)/dependencies",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        gradebookMode: "detail",
        breadcrumb: "Course list",
        breadcrumbParents: [...sectionCrumbs("gradebook"), { label: "Gradebooks", route: { name: "AdminGradebooks" } }],
      },
      component: () => import("../views/admin/AdminGradebooks.vue"),
    },
    {
      name: "AdminGradeModels",
      path: "grade-models",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Grading model",
        breadcrumbParents: sectionCrumbs("courses"),
      },
      component: () => import("../views/admin/GradeModels.vue"),
    },
    {
      name: "AdminLanguages",
      path: "languages",
      meta: {
        breadcrumbParents: sectionCrumbs("platform"),
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Chamilo Portal Languages",
      },
      component: () => import("../views/admin/LanguageAdministration.vue"),
      props: { mode: "list" },
    },
    {
      name: "AdminLanguageEdit",
      path: "languages/:id(\\d+)/edit",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("platform"),
          { label: "Chamilo Portal Languages", route: { name: "AdminLanguages" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit",
      },
      component: () => import("../views/admin/LanguageAdministration.vue"),
      props: { mode: "edit" },
    },
    {
      name: "AdminSubLanguageCreate",
      path: "languages/:id(\\d+)/create-sub-language",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("platform"),
          { label: "Chamilo Portal Languages", route: { name: "AdminLanguages" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Create sub-language",
      },
      component: () => import("../views/admin/LanguageAdministration.vue"),
      props: { mode: "create" },
    },
    {
      name: "AdminSubLanguageTerms",
      path: "languages/:id(\\d+)/terms",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("platform"),
          { label: "Chamilo Portal Languages", route: { name: "AdminLanguages" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Add terms to the sub-language",
      },
      component: () => import("../views/admin/LanguageAdministration.vue"),
      props: { mode: "terms" },
    },
    ...courseCategoryRoutes,
    {
      name: "AdminLearnerCoachUsage",
      path: "ai/student-success-usage",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Learner analysis usage",
        breadcrumbParents: sectionCrumbs("tracking"),
      },
      component: () => import("../views/studentSuccess/LearnerCoachUsageView.vue"),
    },
    {
      name: "AdminOpenBadge3",
      path: "open-badges3",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Open Badges 3.0",
        breadcrumbParents: sectionCrumbs("security"),
      },
      component: () => import("../views/admin/OpenBadge3Admin.vue"),
    },
    {
      name: "AdminLoginAttempts",
      path: "security/login-attempts",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Login attempts",
        breadcrumbParents: sectionCrumbs("security"),
      },
      component: () => import("../views/admin/SecurityReports.vue"),
      props: { mode: "login" },
    },
    {
      name: "AdminSimpleIds",
      path: "security/simple-ids",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Simple IDS",
        breadcrumbParents: sectionCrumbs("security"),
      },
      component: () => import("../views/admin/SecurityReports.vue"),
      props: { mode: "ids" },
    },
    {
      name: "AdminPasswordStrength",
      path: "security/password-strength",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Password strength checker",
        breadcrumbParents: sectionCrumbs("security"),
      },
      component: () => import("../views/admin/PasswordStrength.vue"),
    },
    {
      name: "AdminFileIntegrity",
      path: "security/file-integrity",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "File integrity",
        breadcrumbParents: sectionCrumbs("security"),
      },
      component: () => import("../views/admin/FileIntegrity.vue"),
    },
    {
      name: "AdminActivitiesAudit",
      path: "activities-audit",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Activities audit",
        breadcrumbParents: sectionCrumbs("security"),
      },
      component: () => import("../views/admin/ActivitiesAudit.vue"),
    },
    {
      name: "AdminAntivirusScans",
      path: "antivirus-scans",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Antivirus scan report",
        breadcrumbParents: sectionCrumbs("security"),
      },
      component: () => import("../views/admin/AntivirusScans.vue"),
    },
    {
      name: "SurveyTemplateList",
      path: "survey-templates",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Survey templates",
        breadcrumbParents: sectionCrumbs("platform"),
      },
      component: () => import("../views/surveytemplate/SurveyTemplateList.vue"),
    },
    {
      name: "SurveyTemplateCreate",
      path: "survey-templates/create",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Create survey template",
        breadcrumbParents: surveyTemplateCrumbs,
      },
      component: () => import("../views/surveytemplate/SurveyTemplateEdit.vue"),
    },
    {
      name: "SurveyTemplateEdit",
      path: "survey-templates/:id(\\d+)/edit",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit survey template",
        breadcrumbParents: surveyTemplateCrumbs,
      },
      component: () => import("../views/surveytemplate/SurveyTemplateEdit.vue"),
    },
    {
      name: "SurveyTemplateQuestions",
      path: "survey-templates/:id(\\d+)/questions",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Survey template questions",
        breadcrumbParents: surveyTemplateCrumbs,
      },
      component: () => import("../views/surveytemplate/SurveyTemplateQuestions.vue"),
    },
    {
      name: "SupportBotTreeList",
      path: "support-bot",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Support bot",
        breadcrumbParents: sectionCrumbs("tracking"),
      },
      component: () => import("../views/supportbot/SupportBotTreeList.vue"),
    },
    {
      name: "SupportBotTreeCreate",
      path: "support-bot/create",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Create support bot tree",
        breadcrumbParents: supportBotCrumbs,
      },
      component: () => import("../views/supportbot/SupportBotTreeEdit.vue"),
    },
    {
      name: "SupportBotTreeEdit",
      path: "support-bot/:id(\\d+)/edit",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit support bot tree",
        breadcrumbParents: supportBotCrumbs,
      },
      component: () => import("../views/supportbot/SupportBotTreeEdit.vue"),
    },
    {
      name: "SupportBotConversationList",
      path: "support-bot/:id(\\d+)/conversations",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Support bot conversations",
        breadcrumbParents: supportBotCrumbs,
      },
      component: () => import("../views/supportbot/SupportBotConversationList.vue"),
    },
    {
      name: "SupportBotConversationDetail",
      path: "support-bot/:id(\\d+)/conversations/:conversationId(\\d+)",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Support bot conversation",
        breadcrumbParents: supportBotCrumbs,
      },
      component: () => import("../views/supportbot/SupportBotConversationDetail.vue"),
    },
    {
      name: "AdminConfigurationColors",
      path: "configuration/colors",
      meta: {
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Colors",
        breadcrumbParents: adminOnlyCrumbs("settings"),
      },
      component: () => import("../views/admin/AdminConfigureColors.vue"),
    },
    {
      path: "gdpr/requests",
      name: "AdminGdprRequests",
      meta: {
        breadcrumbParents: sectionCrumbs("data_privacy"),
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "User consent list",
      },
      component: () => import("../views/admin/GdprRequests.vue"),
    },
    {
      path: "gdpr/third-parties",
      name: "ThirdPartyManager",
      meta: {
        breadcrumbParents: sectionCrumbs("data_privacy"),
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Third parties",
      },
      component: () => import("../views/admin/ThirdPartyManager.vue"),
    },
    {
      path: "gdpr/data-exchanges/:thirdPartyId?",
      name: "DataExchangeManager",
      meta: {
        breadcrumbParents: sectionCrumbs("data_privacy"),
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Data exchanges",
      },
      component: () => import("../views/admin/DataExchangeManager.vue"),
    },
    {
      name: "TermsConditionsList",
      path: "terms-conditions",
      meta: {
        breadcrumbParents: sectionCrumbs("platform"),
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Terms and conditions",
      },
      component: () => import("../views/terms/TermsList.vue"),
    },
    {
      name: "TermsConditionsEdit",
      path: "terms-conditions/edit",
      meta: { breadcrumbParents: termsCrumbs, requiresAdmin: true, showBreadcrumb: true, breadcrumb: "Edit" },
      component: () => import("../views/terms/TermsEdit.vue"),
    },
    {
      name: "TermsConditionsView",
      path: "terms-conditions/view",
      meta: { breadcrumbParents: termsCrumbs, requiresAdmin: true, showBreadcrumb: true, breadcrumb: "Show" },
      component: () => import("../views/terms/Terms.vue"),
    },
    {
      name: "AdminUserList",
      path: "user-list",
      meta: {
        breadcrumbParents: sectionCrumbs("users"),
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "User list",
      },
      component: () => import("../views/admin/UserList.vue"),
    },
    {
      name: "AdminUserExport",
      path: "user-export",
      meta: {
        breadcrumbParents: sectionCrumbs("users"),
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Export users list",
      },
      component: () => import("../views/admin/UserExport.vue"),
    },
    {
      name: "AdminUserImport",
      path: "user-import",
      meta: {
        breadcrumbParents: sectionCrumbs("users"),
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Import users list",
      },
      component: () => import("../views/admin/UserImport.vue"),
    },
    {
      name: "AdminUserUpdateImport",
      path: "user-update-import",
      meta: {
        breadcrumbParents: sectionCrumbs("users"),
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit users list",
      },
      component: () => import("../views/admin/UserUpdateImport.vue"),
    },
    {
      name: "AdminUserAnonymizeImport",
      path: "user-anonymize-import",
      meta: {
        breadcrumbParents: sectionCrumbs("users"),
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Anonymise users list",
      },
      component: () => import("../views/admin/UserAnonymizeImport.vue"),
    },
    {
      name: "AdminUserAdd",
      path: "user-add",
      meta: {
        breadcrumbParents: sectionCrumbs("users"),
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Add a user",
      },
      component: () => import("../views/admin/UserAdd.vue"),
    },
    {
      name: "AdminUserInformation",
      path: "user-information/:userId(\\d+)",
      meta: {
        breadcrumbParents: (route) =>
          typeof route.query.id_session === "string" &&
          /^\d+$/.test(route.query.id_session) &&
          Number(route.query.id_session) > 0
            ? sessionOverviewCrumbs(route)
            : [...sectionCrumbs("users"), { label: "User list", route: { name: "AdminUserList" } }],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "User information",
      },
      component: () => import("../views/admin/UserInformation.vue"),
    },
    {
      name: "AdminUserEdit",
      path: "user-edit/:userId",
      meta: {
        breadcrumbParents: sectionCrumbs("users"),
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit user information",
      },
      component: () => import("../views/admin/UserEdit.vue"),
    },
    {
      name: "AdminQuestionBank",
      path: "questions",
      meta: {
        requiresQuestionManager: true,
        showBreadcrumb: true,
        breadcrumb: "Questions",
        breadcrumbParents: adminOnlyCrumbs("courses"),
      },
      component: () => import("../views/admin/QuestionBank.vue"),
    },
    {
      name: "AdminBuyCoursesCourseLifecycle",
      path: "buycourses/course-lifecycle",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Course lifecycle",
        breadcrumbParents: sectionCrumbs("courses"),
      },
      component: () => import("../views/admin/BuyCoursesCourseLifecycle.vue"),
    },
    {
      name: "AdminCourseUserImport",
      path: "course-user-import",
      meta: {
        breadcrumbParents: sectionCrumbs("courses"),
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Import users list",
      },
      component: () => import("../views/admin/CourseUserImport.vue"),
    },
    {
      name: "AdminCourseEnrollment",
      path: "course-enrollment",
      meta: {
        breadcrumbParents: sectionCrumbs("courses"),
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Add users to course",
      },
      component: () => import("../views/admin/CourseEnrollment.vue"),
    },
    {
      name: "AdminCourseImport",
      path: "course-import",
      meta: {
        breadcrumbParents: sectionCrumbs("courses"),
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Import courses list",
      },
      component: () => import("../views/admin/CourseImport.vue"),
    },
    {
      name: "AdminSpecialExports",
      path: "special-exports",
      meta: {
        breadcrumbParents: adminOnlyCrumbs("tracking"),
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Special exports",
      },
      component: () => import("../views/admin/SpecialExports.vue"),
    },
    {
      name: "AdminCertificatesExport",
      path: "certificates-export",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("tracking"),
          { label: "Reports catalog", route: { name: "AdminReportsCatalog" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Export certificates",
      },
      component: () => import("../views/admin/CertificatesExport.vue"),
    },
    {
      name: "AdminCourseExport",
      path: "course-export",
      meta: {
        breadcrumbParents: sectionCrumbs("courses"),
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Export courses",
      },
      component: () => import("../views/admin/CourseExport.vue"),
    },
    {
      name: "AdminCourseAdd",
      path: "course-add",
      meta: {
        breadcrumbParents: [...sectionCrumbs("courses"), { label: "Course list", route: { name: "AdminCourseList" } }],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Create a course",
      },
      component: () => import("../views/admin/CourseAdd.vue"),
    },
    {
      name: "AdminCourseEdit",
      path: "course-edit/:id(\\d+)",
      meta: {
        breadcrumbParents: [...sectionCrumbs("courses"), { label: "Course list", route: { name: "AdminCourseList" } }],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit course information",
      },
      component: () => import("../views/admin/CourseEdit.vue"),
    },
    {
      name: "AdminCourseInformation",
      path: "course-information/:id(\\d+)",
      meta: {
        breadcrumbParents: [...sectionCrumbs("courses"), { label: "Course list", route: { name: "AdminCourseList" } }],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Course information",
      },
      component: () => import("../views/admin/CourseInformation.vue"),
    },
    {
      name: "AdminCourseRequestsPending",
      path: "course-requests/pending",
      meta: {
        breadcrumbParents: sectionCrumbs("courses"),
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Review incoming course requests",
      },
      props: { status: 0 },
      component: () => import("../views/admin/CourseRequestList.vue"),
    },
    {
      name: "AdminCourseRequestsAccepted",
      path: "course-requests/accepted",
      meta: {
        breadcrumbParents: sectionCrumbs("courses"),
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Accepted course requests",
      },
      props: { status: 1 },
      component: () => import("../views/admin/CourseRequestList.vue"),
    },
    {
      name: "AdminCourseRequestsRejected",
      path: "course-requests/rejected",
      meta: {
        breadcrumbParents: sectionCrumbs("courses"),
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Rejected course requests",
      },
      props: { status: 2 },
      component: () => import("../views/admin/CourseRequestList.vue"),
    },
    {
      name: "AdminCourseRequestEdit",
      path: "course-requests/edit/:id(\\d+)",
      meta: {
        breadcrumbParents: sectionCrumbs("courses"),
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit a course request",
      },
      component: () => import("../views/admin/CourseRequestEdit.vue"),
    },
    {
      name: "AdminCourseList",
      path: "course-list",
      meta: {
        breadcrumbParents: sectionCrumbs("courses"),
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Course list",
      },
      component: () => import("../views/admin/CourseList.vue"),
    },
    {
      name: "AdminListIcons",
      path: "list-icons",
      meta: {
        breadcrumbParents: sectionCrumbs("settings"),
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Icons",
      },
      component: () => import("../views/admin/ListIcons.vue"),
    },
    {
      name: "AdminStatistics",
      path: "statistics",
      // The last crumb names the report the query asks for, and is omitted when there is
      // none, so the trail reads "Administration / Statistics" on the bare page.
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: (route) => activeReportLabelKey(route),
        breadcrumbParents: [...sectionCrumbs("tracking"), { label: "Statistics", route: { name: "AdminStatistics" } }],
      },
      component: () => import("../views/admin/AdminStatisticsView.vue"),
    },
    {
      name: "AdminSystemStatus",
      path: "system-status",
      meta: {
        breadcrumbParents: sectionCrumbs("settings"),
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "System status",
      },
      component: () => import("../views/admin/SystemStatus.vue"),
    },
    {
      name: "AdminSystemUpdate",
      path: "system-update",
      meta: {
        breadcrumbParents: sectionCrumbs("settings"),
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "System update",
      },
      component: () => import("../views/admin/SystemUpdate.vue"),
    },
    {
      name: "AdminSessionScheduledAnnouncements",
      path: "session-scheduled-announcements/:sessionId(\\d+)",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("sessions"),
          { label: "Session list", route: { name: "AdminSessionList" } },
        ],
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Scheduled announcements",
      },
      component: () => import("../views/admin/SessionScheduledAnnouncements.vue"),
    },
    {
      name: "AdminSessionAdd",
      path: "session-add",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("sessions"),
          { label: "Session list", route: { name: "AdminSessionList" } },
        ],
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Add a training session",
      },
      component: () => import("../views/admin/SessionAdd.vue"),
    },
    {
      name: "AdminSessionEdit",
      path: "session-edit",
      meta: {
        breadcrumbParents: sessionOverviewCrumbs,
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit this session",
      },
      component: () => import("../views/admin/SessionEdit.vue"),
    },
    {
      name: "AdminSessionAddCourses",
      path: "session-add-courses",
      meta: {
        breadcrumbParents: (route) =>
          ["1", "true"].includes(route.query.add)
            ? [...sectionCrumbs("sessions"), { label: "Session list", route: { name: "AdminSessionList" } }]
            : sessionCourseCrumbs(route),
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Add courses to this session",
      },
      component: () => import("../views/admin/SessionEnrollmentStep.vue"),
      props: { kind: "courses" },
    },
    {
      name: "AdminSessionAddUsers",
      path: "session-add-users",
      meta: {
        breadcrumbParents: (route) =>
          ["1", "true"].includes(route.query.add)
            ? [...sectionCrumbs("sessions"), { label: "Session list", route: { name: "AdminSessionList" } }]
            : sessionOverviewCrumbs(route),
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Subscribe users to this session",
      },
      component: () => import("../views/admin/SessionEnrollmentStep.vue"),
      props: { kind: "users" },
    },
    {
      name: "AdminSessionOverview",
      path: "session-overview",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("sessions"),
          { label: "Session list", route: { name: "AdminSessionList" } },
        ],
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Session overview",
      },
      component: () => import("../views/admin/SessionOverview.vue"),
    },
    {
      name: "AdminSessionResourceSequence",
      path: "session-resource-sequence",
      meta: {
        breadcrumbParents: [...sectionCrumbs("sessions")],
        requiresGlobalAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Resources sequencing",
      },
      component: () => import("../views/admin/ResourceSequence.vue"),
      props: { type: 2 },
    },
    {
      name: "AdminCourseResourceSequence",
      path: "course-resource-sequence",
      meta: {
        breadcrumbParents: [...sectionCrumbs("courses")],
        requiresGlobalAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Resources sequencing",
      },
      component: () => import("../views/admin/ResourceSequence.vue"),
      props: { type: 1 },
    },
    {
      name: "AdminSessionExtraFields",
      path: "session-extra-fields",
      meta: {
        breadcrumbParents: [...sectionCrumbs("sessions")],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Manage session fields",
      },
      component: () => import("../views/admin/SessionExtraFields.vue"),
      props: { mode: "list" },
    },
    {
      name: "AdminSessionExtraFieldAdd",
      path: "session-extra-field-add",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("sessions"),
          { label: "Manage session fields", route: { name: "AdminSessionExtraFields" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Add",
      },
      component: () => import("../views/admin/SessionExtraFields.vue"),
      props: { mode: "form" },
    },
    {
      name: "AdminSessionExtraFieldEdit",
      path: "session-extra-field-edit/:id(\\d+)",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("sessions"),
          { label: "Manage session fields", route: { name: "AdminSessionExtraFields" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit",
      },
      component: () => import("../views/admin/SessionExtraFields.vue"),
      props: { mode: "form" },
    },
    {
      name: "AdminSessionExtraFieldOptions",
      path: "session-extra-field-options/:id(\\d+)",
      meta: {
        breadcrumbParents: (route) => [
          ...sectionCrumbs("sessions"),
          { label: "Manage session fields", route: { name: "AdminSessionExtraFields" } },
          { label: "Edit", route: { name: "AdminSessionExtraFieldEdit", params: { id: route.params.id } } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit extra field options",
      },
      component: () => import("../views/admin/SessionExtraFields.vue"),
      props: { mode: "options" },
    },
    {
      name: "AdminSkillDefinitions",
      path: "skill-definitions",
      meta: {
        breadcrumbParents: () =>
          useSecurityStore().isAdmin
            ? sectionCrumbs("skills")
            : [{ label: "Skills wheel", route: { name: "SkillWheel" } }],
        requiresAdmin: true,
        requiresHR: true,
        showBreadcrumb: true,
        breadcrumb: "Manage skills",
      },
      component: () => import("../views/admin/SkillAdministration.vue"),
      props: { mode: "list" },
    },
    {
      name: "AdminSkillBadges",
      path: "skill-badges",
      meta: {
        breadcrumbParents: () => [
          ...(useSecurityStore().isAdmin ? sectionCrumbs("skills") : []),
          { label: "Manage skills", route: { name: "AdminSkillDefinitions" } },
        ],
        requiresAdmin: true,
        requiresHR: true,
        showBreadcrumb: true,
        breadcrumb: "Badges",
      },
      component: () => import("../views/admin/SkillBadgeAdministration.vue"),
      props: { mode: "info" },
    },
    {
      name: "AdminSkillBadgeEdit",
      path: "skill-badges/:id(\\d+)/edit",
      meta: {
        breadcrumbParents: () => [
          ...(useSecurityStore().isAdmin ? sectionCrumbs("skills") : []),
          { label: "Manage skills", route: { name: "AdminSkillDefinitions" } },
        ],
        requiresAdmin: true,
        requiresHR: true,
        showBreadcrumb: true,
        breadcrumb: "Create badge",
      },
      component: () => import("../views/admin/SkillBadgeAdministration.vue"),
      props: { mode: "edit" },
    },
    {
      name: "AdminSkillGradebooks",
      path: "skill-gradebooks",
      meta: {
        breadcrumbParents: () =>
          useSecurityStore().isAdmin
            ? sectionCrumbs("skills")
            : [{ label: "Skills wheel", route: { name: "SkillWheel" } }],
        requiresAdmin: true,
        requiresHR: true,
        showBreadcrumb: true,
        breadcrumb: "Skills and assessments",
      },
      component: () => import("../views/admin/SkillGradebookAdministration.vue"),
      props: { mode: "list" },
    },
    {
      name: "AdminSkillGradebookEdit",
      path: "skill-gradebooks/:id(\\d+)/edit",
      meta: {
        breadcrumbParents: () => [
          ...(useSecurityStore().isAdmin
            ? sectionCrumbs("skills")
            : [{ label: "Skills wheel", route: { name: "SkillWheel" } }]),
          { label: "Skills and assessments", route: { name: "AdminSkillGradebooks" } },
        ],
        requiresAdmin: true,
        requiresHR: true,
        showBreadcrumb: true,
        breadcrumb: "Link a skill to this gradebook",
      },
      component: () => import("../views/admin/SkillGradebookAdministration.vue"),
      props: { mode: "edit" },
    },
    {
      name: "AdminSkillImport",
      path: "skill-import",
      meta: {
        breadcrumbParents: () => [
          ...(useSecurityStore().isAdmin ? sectionCrumbs("skills") : []),
          { label: "Manage skills", route: { name: "AdminSkillDefinitions" } },
        ],
        requiresAdmin: true,
        requiresHR: true,
        showBreadcrumb: true,
        breadcrumb: "Skills import",
      },
      component: () => import("../views/admin/SkillImport.vue"),
    },
    {
      name: "AdminSkillDefinitionCreate",
      path: "skill-definitions/create",
      meta: {
        breadcrumbParents: (route) =>
          route.query.origin === "skill-wheel"
            ? [
                {
                  label: "Skills wheel",
                  route: { name: "SkillWheel", query: { skillId: route.query.return_skill || route.query.parent } },
                },
              ]
            : [
                ...(useSecurityStore().isAdmin ? sectionCrumbs("skills") : []),
                { label: "Manage skills", route: { name: "AdminSkillDefinitions" } },
              ],
        requiresAdmin: true,
        requiresHR: true,
        showBreadcrumb: true,
        breadcrumb: "Create skill",
      },
      component: () => import("../views/admin/SkillAdministration.vue"),
      props: { mode: "form" },
    },
    {
      name: "AdminSkillDefinitionEdit",
      path: "skill-definitions/:id(\\d+)/edit",
      meta: {
        breadcrumbParents: (route) =>
          route.query.origin === "skill-wheel"
            ? [{ label: "Skills wheel", route: { name: "SkillWheel", query: { skillId: route.params.id } } }]
            : [
                ...(useSecurityStore().isAdmin ? sectionCrumbs("skills") : []),
                { label: "Manage skills", route: { name: "AdminSkillDefinitions" } },
              ],
        requiresAdmin: true,
        requiresHR: true,
        showBreadcrumb: true,
        breadcrumb: "Edit skill",
      },
      component: () => import("../views/admin/SkillAdministration.vue"),
      props: { mode: "form" },
    },
    {
      name: "AdminSkillDefinitionTranslate",
      path: "skill-definitions/:id(\\d+)/translations/:field(name|code)",
      meta: {
        breadcrumbParents: (route) => [
          ...sectionCrumbs("skills"),
          { label: "Manage skills", route: { name: "AdminSkillDefinitions" } },
          {
            label: "Edit skill",
            route: { name: "AdminSkillDefinitionEdit", params: { id: route.params.id }, query: route.query },
          },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Translate this term",
      },
      component: () => import("../views/admin/SkillAdministration.vue"),
      props: { mode: "translation" },
    },
    {
      name: "AdminSkillLevelAssignments",
      path: "skill-levels",
      meta: {
        breadcrumbParents: [...sectionCrumbs("skills")],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Manage skills levels",
      },
      component: () => import("../views/admin/SkillLevelAdministration.vue"),
      props: { kind: "assignments", mode: "list" },
    },
    {
      name: "AdminSkillLevelAssignmentEdit",
      path: "skill-levels/:id(\\d+)/edit",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("skills"),
          { label: "Manage skills levels", route: { name: "AdminSkillLevelAssignments" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit",
      },
      component: () => import("../views/admin/SkillLevelAdministration.vue"),
      props: { kind: "assignments", mode: "form" },
    },
    {
      name: "AdminSkillLevelProfiles",
      path: "skill-levels/profiles",
      meta: {
        breadcrumbParents: [...sectionCrumbs("skills")],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Skill level profiles",
      },
      component: () => import("../views/admin/SkillLevelAdministration.vue"),
      props: { kind: "profiles", mode: "list" },
    },
    {
      name: "AdminSkillLevelProfileAdd",
      path: "skill-levels/profiles/create",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("skills"),
          { label: "Skill level profiles", route: { name: "AdminSkillLevelProfiles" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Add profile",
      },
      component: () => import("../views/admin/SkillLevelAdministration.vue"),
      props: { kind: "profiles", mode: "form" },
    },
    {
      name: "AdminSkillLevelProfileEdit",
      path: "skill-levels/profiles/:id(\\d+)/edit",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("skills"),
          { label: "Skill level profiles", route: { name: "AdminSkillLevelProfiles" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit",
      },
      component: () => import("../views/admin/SkillLevelAdministration.vue"),
      props: { kind: "profiles", mode: "form" },
    },
    {
      name: "AdminSkillLevels",
      path: "skill-levels/levels",
      meta: {
        breadcrumbParents: [...sectionCrumbs("skills")],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Skill levels",
      },
      component: () => import("../views/admin/SkillLevelAdministration.vue"),
      props: { kind: "levels", mode: "list" },
    },
    {
      name: "AdminSkillLevelAdd",
      path: "skill-levels/levels/create",
      meta: {
        breadcrumbParents: [...sectionCrumbs("skills"), { label: "Skill levels", route: { name: "AdminSkillLevels" } }],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Add level",
      },
      component: () => import("../views/admin/SkillLevelAdministration.vue"),
      props: { kind: "levels", mode: "form" },
    },
    {
      name: "AdminSkillLevelEdit",
      path: "skill-levels/levels/:id(\\d+)/edit",
      meta: {
        breadcrumbParents: [...sectionCrumbs("skills"), { label: "Skill levels", route: { name: "AdminSkillLevels" } }],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit",
      },
      component: () => import("../views/admin/SkillLevelAdministration.vue"),
      props: { kind: "levels", mode: "form" },
    },
    {
      name: "AdminContactCategories",
      path: "contact-categories",
      meta: {
        breadcrumbParents: [...sectionCrumbs("platform")],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Contact form categories",
      },
      component: () => import("../views/admin/ContactCategoryAdministration.vue"),
      props: { mode: "list" },
    },
    {
      name: "AdminContactCategoryAdd",
      path: "contact-categories/create",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("platform"),
          { label: "Contact form categories", route: { name: "AdminContactCategories" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Add a category",
      },
      component: () => import("../views/admin/ContactCategoryAdministration.vue"),
      props: { mode: "form" },
    },
    {
      name: "AdminContactCategoryEdit",
      path: "contact-categories/:id(\\d+)/edit",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("platform"),
          { label: "Contact form categories", route: { name: "AdminContactCategories" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit category",
      },
      component: () => import("../views/admin/ContactCategoryAdministration.vue"),
      props: { mode: "form" },
    },
    {
      name: "AdminContactCategoryShow",
      path: "contact-categories/:id(\\d+)",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("platform"),
          { label: "Contact form categories", route: { name: "AdminContactCategories" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "View",
      },
      component: () => import("../views/admin/ContactCategoryAdministration.vue"),
      props: { mode: "show" },
    },
    {
      name: "AdminNotificationEvents",
      path: "notification-events",
      meta: {
        breadcrumbParents: [...sectionCrumbs("platform")],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Notifications",
      },
      component: () => import("../views/admin/NotificationEventAdministration.vue"),
      props: { mode: "list" },
    },
    {
      name: "AdminNotificationEventAdd",
      path: "notification-events/create",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("platform"),
          { label: "Notifications", route: { name: "AdminNotificationEvents" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Add notification",
      },
      component: () => import("../views/admin/NotificationEventAdministration.vue"),
      props: { mode: "form" },
    },
    {
      name: "AdminNotificationEventEdit",
      path: "notification-events/:id(\\d+)/edit",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("platform"),
          { label: "Notifications", route: { name: "AdminNotificationEvents" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit notification",
      },
      component: () => import("../views/admin/NotificationEventAdministration.vue"),
      props: { mode: "form" },
    },
    {
      name: "AdminSystemAnnouncements",
      path: "system-announcements",
      meta: {
        breadcrumbParents: adminOnlyCrumbs("platform"),
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Portal news",
      },
      component: () => import("../views/admin/SystemAnnouncementAdministration.vue"),
      props: { mode: "list" },
    },
    {
      name: "AdminSystemAnnouncementAdd",
      path: "system-announcements/create",
      meta: {
        breadcrumbParents: () => [
          ...adminOnlyCrumbs("platform")(),
          { label: "Portal news", route: { name: "AdminSystemAnnouncements" } },
        ],
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Add an announcement",
      },
      component: () => import("../views/admin/SystemAnnouncementAdministration.vue"),
      props: { mode: "form" },
    },
    {
      name: "AdminSystemAnnouncementEdit",
      path: "system-announcements/:announcementId(\\d+)/edit",
      meta: {
        breadcrumbParents: () => [
          ...adminOnlyCrumbs("platform")(),
          { label: "Portal news", route: { name: "AdminSystemAnnouncements" } },
        ],
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit News",
      },
      component: () => import("../views/admin/SystemAnnouncementAdministration.vue"),
      props: { mode: "form" },
    },
    {
      name: "AdminSystemTemplates",
      path: "system-templates",
      meta: {
        breadcrumbParents: [...sectionCrumbs("platform")],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "System templates",
      },
      component: () => import("../views/admin/AdminTemplates.vue"),
      props: { kind: "system", mode: "list" },
    },
    {
      name: "AdminSystemTemplatesAdd",
      path: "system-templates/create",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("platform"),
          { label: "System templates", route: { name: "AdminSystemTemplates" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Add a template",
      },
      component: () => import("../views/admin/AdminTemplates.vue"),
      props: { kind: "system", mode: "form" },
    },
    {
      name: "AdminSystemTemplatesEdit",
      path: "system-templates/:id(\\d+)/edit",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("platform"),
          { label: "System templates", route: { name: "AdminSystemTemplates" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Template edition",
      },
      component: () => import("../views/admin/AdminTemplates.vue"),
      props: { kind: "system", mode: "form" },
    },
    {
      name: "AdminCommonFiles",
      path: "common-files",
      meta: {
        breadcrumbParents: [...sectionCrumbs("platform")],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Common files",
      },
      component: () => import("../views/admin/AdminCommonFiles.vue"),
    },
    {
      name: "AdminMailTemplates",
      path: "mail-templates",
      meta: {
        breadcrumbParents: [...sectionCrumbs("platform")],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Mail templates",
      },
      component: () => import("../views/admin/AdminTemplates.vue"),
      props: { kind: "mail", mode: "list" },
    },
    {
      name: "AdminMailTemplatesAdd",
      path: "mail-templates/create",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("platform"),
          { label: "Mail templates", route: { name: "AdminMailTemplates" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Add a template",
      },
      component: () => import("../views/admin/AdminTemplates.vue"),
      props: { kind: "mail", mode: "form" },
    },
    {
      name: "AdminMailTemplatesEdit",
      path: "mail-templates/:id(\\d+)/edit",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("platform"),
          { label: "Mail templates", route: { name: "AdminMailTemplates" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Template edition",
      },
      component: () => import("../views/admin/AdminTemplates.vue"),
      props: { kind: "mail", mode: "form" },
    },
    {
      name: "AdminManagePlugins",
      path: "manage-plugins",
      meta: {
        breadcrumbParents: [...sectionCrumbs("platform")],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Manage plugins",
      },
      component: () => import("../views/admin/ManagePlugins.vue"),
    },
    {
      name: "AdminPluginRegions",
      path: "plugin-regions",
      meta: {
        breadcrumbParents: [...sectionCrumbs("platform")],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Plugin regions",
      },
      component: () => import("../views/admin/PluginRegions.vue"),
    },
    {
      name: "AdminSpecificSearchFields",
      path: "specific-search-fields",
      meta: {
        breadcrumbParents: [...sectionCrumbs("settings")],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Specific search fields",
      },
      component: () => import("../views/admin/SpecificSearchFields.vue"),
      props: { mode: "list" },
    },
    {
      name: "AdminSpecificSearchFieldAdd",
      path: "specific-search-field-add",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("settings"),
          { label: "Specific search fields", route: { name: "AdminSpecificSearchFields" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Add a specific search field",
      },
      component: () => import("../views/admin/SpecificSearchFields.vue"),
      props: { mode: "form" },
    },
    {
      name: "AdminSpecificSearchFieldEdit",
      path: "specific-search-field-edit/:id(\\d+)",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("settings"),
          { label: "Specific search fields", route: { name: "AdminSpecificSearchFields" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit specific search field",
      },
      component: () => import("../views/admin/SpecificSearchFields.vue"),
      props: { mode: "form" },
    },
    {
      name: "AdminExtraFieldDirectory",
      path: "extra-fields",
      meta: {
        breadcrumbParents: [...sectionCrumbs("platform")],
        requiresGlobalAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Extra fields",
      },
      component: () => import("../views/admin/ExtraFieldDirectory.vue"),
    },
    // The fields of the other items: assignments, learning paths, careers...
    {
      name: "AdminItemExtraFields",
      path: ":handler([a-z_]+)-extra-fields",
      meta: {
        breadcrumbParents: extraFieldCrumbs,
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "List",
      },
      component: () => import("../views/admin/SessionExtraFields.vue"),
      props: (route) => ({ handler: route.params.handler, mode: "list" }),
    },
    {
      name: "AdminItemExtraFieldAdd",
      path: ":handler([a-z_]+)-extra-field-add",
      meta: {
        breadcrumbParents: (route) => [
          ...extraFieldCrumbs(),
          {
            label: route.params.handler,
            route: { name: "AdminItemExtraFields", params: { handler: route.params.handler } },
          },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Add",
      },
      component: () => import("../views/admin/SessionExtraFields.vue"),
      props: (route) => ({ handler: route.params.handler, mode: "form" }),
    },
    {
      name: "AdminItemExtraFieldEdit",
      path: ":handler([a-z_]+)-extra-field-edit/:id(\\d+)",
      meta: {
        breadcrumbParents: (route) => [
          ...extraFieldCrumbs(),
          {
            label: route.params.handler,
            route: { name: "AdminItemExtraFields", params: { handler: route.params.handler } },
          },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit",
      },
      component: () => import("../views/admin/SessionExtraFields.vue"),
      props: (route) => ({ handler: route.params.handler, mode: "form" }),
    },
    {
      name: "AdminItemExtraFieldOptions",
      path: ":handler([a-z_]+)-extra-field-options/:id(\\d+)",
      meta: {
        breadcrumbParents: (route) => [
          ...extraFieldCrumbs(),
          {
            label: route.params.handler,
            route: { name: "AdminItemExtraFields", params: { handler: route.params.handler } },
          },
          { label: "Edit", route: { name: "AdminItemExtraFieldEdit", params: route.params } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit extra field options",
      },
      component: () => import("../views/admin/SessionExtraFields.vue"),
      props: (route) => ({ handler: route.params.handler, mode: "options" }),
    },
    {
      name: "AdminUserExtraFields",
      path: "user-extra-fields",
      meta: {
        breadcrumbParents: [...sectionCrumbs("users")],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Profiling",
      },
      component: () => import("../views/admin/SessionExtraFields.vue"),
      props: { handler: "user", mode: "list" },
    },
    {
      name: "AdminUserExtraFieldAdd",
      path: "user-extra-field-add",
      meta: {
        breadcrumbParents: [...sectionCrumbs("users"), { label: "Profiling", route: { name: "AdminUserExtraFields" } }],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Add",
      },
      component: () => import("../views/admin/SessionExtraFields.vue"),
      props: { handler: "user", mode: "form" },
    },
    {
      name: "AdminUserExtraFieldEdit",
      path: "user-extra-field-edit/:id(\\d+)",
      meta: {
        breadcrumbParents: [...sectionCrumbs("users"), { label: "Profiling", route: { name: "AdminUserExtraFields" } }],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit",
      },
      component: () => import("../views/admin/SessionExtraFields.vue"),
      props: { handler: "user", mode: "form" },
    },
    {
      name: "AdminUserExtraFieldOptions",
      path: "user-extra-field-options/:id(\\d+)",
      meta: {
        breadcrumbParents: (route) => [
          ...sectionCrumbs("users"),
          { label: "Profiling", route: { name: "AdminUserExtraFields" } },
          { label: "Edit", route: { name: "AdminUserExtraFieldEdit", params: { id: route.params.id } } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit extra field options",
      },
      component: () => import("../views/admin/SessionExtraFields.vue"),
      props: { handler: "user", mode: "options" },
    },
    {
      name: "AdminCourseExtraFields",
      path: "course-extra-fields",
      meta: {
        breadcrumbParents: [...sectionCrumbs("courses")],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Manage extra fields for courses",
      },
      component: () => import("../views/admin/SessionExtraFields.vue"),
      props: { handler: "course", mode: "list" },
    },
    {
      name: "AdminCourseExtraFieldAdd",
      path: "course-extra-field-add",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("courses"),
          { label: "Manage extra fields for courses", route: { name: "AdminCourseExtraFields" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Add",
      },
      component: () => import("../views/admin/SessionExtraFields.vue"),
      props: { handler: "course", mode: "form" },
    },
    {
      name: "AdminCourseExtraFieldEdit",
      path: "course-extra-field-edit/:id(\\d+)",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("courses"),
          { label: "Manage extra fields for courses", route: { name: "AdminCourseExtraFields" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit",
      },
      component: () => import("../views/admin/SessionExtraFields.vue"),
      props: { handler: "course", mode: "form" },
    },
    {
      name: "AdminCourseExtraFieldOptions",
      path: "course-extra-field-options/:id(\\d+)",
      meta: {
        breadcrumbParents: (route) => [
          ...sectionCrumbs("courses"),
          { label: "Manage extra fields for courses", route: { name: "AdminCourseExtraFields" } },
          { label: "Edit", route: { name: "AdminCourseExtraFieldEdit", params: { id: route.params.id } } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit extra field options",
      },
      component: () => import("../views/admin/SessionExtraFields.vue"),
      props: { handler: "course", mode: "options" },
    },
    {
      name: "AdminPlatformLdapImport",
      path: "ldap-users-import",
      meta: {
        breadcrumbParents: sectionCrumbs("users"),
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Import LDAP users into the platform",
      },
      component: () => import("../views/admin/LdapImport.vue"),
      props: { mode: "platform" },
    },
    {
      name: "AdminCourseLdapImport",
      path: "ldap-course-import",
      meta: {
        breadcrumbParents: sectionCrumbs("courses"),
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Import LDAP users into a course",
      },
      component: () => import("../views/admin/LdapImport.vue"),
      props: { mode: "course" },
    },
    {
      name: "AdminSessionLdapImport",
      path: "session-ldap-import",
      meta: {
        breadcrumbParents: [...sectionCrumbs("sessions")],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Import LDAP users into a session",
      },
      component: () => import("../views/admin/SessionLdapImport.vue"),
    },
    {
      name: "AdminCareerDashboard",
      path: "career-dashboard",
      meta: {
        breadcrumbParents: [...sectionCrumbs("sessions")],
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Careers and promotions",
      },
      component: () => import("../views/admin/CareerDashboard.vue"),
    },
    {
      name: "AdminCareerList",
      path: "careers",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("sessions"),
          { label: "Careers and promotions", route: { name: "AdminCareerDashboard" } },
        ],
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Careers",
      },
      component: () => import("../views/admin/CareerManagementList.vue"),
      props: { kind: "careers" },
    },
    {
      name: "AdminCareerDiagram",
      path: "careers/:id(\\d+)/diagram",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("sessions"),
          { label: "Careers and promotions", route: { name: "AdminCareerDashboard" } },
          { label: "Careers", route: { name: "AdminCareerList" } },
        ],
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Diagram",
      },
      component: () => import("../views/admin/CareerDiagram.vue"),
    },
    {
      name: "AdminCareerAdd",
      path: "careers/add",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("sessions"),
          { label: "Careers and promotions", route: { name: "AdminCareerDashboard" } },
          { label: "Careers", route: { name: "AdminCareerList" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Add",
      },
      component: () => import("../views/admin/CareerManagementForm.vue"),
      props: { kind: "careers" },
    },
    {
      name: "AdminCareerEdit",
      path: "careers/:id(\\d+)/edit",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("sessions"),
          { label: "Careers and promotions", route: { name: "AdminCareerDashboard" } },
          { label: "Careers", route: { name: "AdminCareerList" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit",
      },
      component: () => import("../views/admin/CareerManagementForm.vue"),
      props: { kind: "careers" },
    },
    {
      name: "AdminPromotionList",
      path: "promotions",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("sessions"),
          { label: "Careers and promotions", route: { name: "AdminCareerDashboard" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Promotions",
      },
      component: () => import("../views/admin/CareerManagementList.vue"),
      props: { kind: "promotions" },
    },
    {
      name: "AdminPromotionAdd",
      path: "promotions/add",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("sessions"),
          { label: "Careers and promotions", route: { name: "AdminCareerDashboard" } },
          { label: "Promotions", route: { name: "AdminPromotionList" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Add",
      },
      component: () => import("../views/admin/CareerManagementForm.vue"),
      props: { kind: "promotions" },
    },
    {
      name: "AdminPromotionEdit",
      path: "promotions/:id(\\d+)/edit",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("sessions"),
          { label: "Careers and promotions", route: { name: "AdminCareerDashboard" } },
          { label: "Promotions", route: { name: "AdminPromotionList" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit",
      },
      component: () => import("../views/admin/CareerManagementForm.vue"),
      props: { kind: "promotions" },
    },
    {
      name: "AdminCareerOperations",
      path: "careers/:id(\\d+)/operations",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("sessions"),
          { label: "Careers and promotions", route: { name: "AdminCareerDashboard" } },
          { label: "Careers", route: { name: "AdminCareerList" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Settings",
      },
      component: () => import("../views/admin/CareerOperations.vue"),
      props: { kind: "careers" },
    },
    {
      name: "AdminPromotionOperations",
      path: "promotions/:id(\\d+)/operations",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("sessions"),
          { label: "Careers and promotions", route: { name: "AdminCareerDashboard" } },
          { label: "Promotions", route: { name: "AdminPromotionList" } },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Subscribe sessions to promotions",
      },
      component: () => import("../views/admin/CareerOperations.vue"),
      props: { kind: "promotions" },
    },
    {
      name: "AdminExerciseResultsExport",
      path: "exercise-results-export",
      meta: {
        breadcrumbParents: [...sectionCrumbs("sessions")],
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Export all test results",
      },
      component: () => import("../views/admin/ExerciseResultsExport.vue"),
    },
    {
      name: "AdminSessionResultsMove",
      path: "session-results-move",
      meta: {
        breadcrumbParents: [...sectionCrumbs("sessions")],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Move users results from base course to a session",
      },
      component: () => import("../views/admin/SessionResultsMove.vue"),
    },
    {
      name: "AdminSessionCourseCopy",
      path: "session-course-copy",
      meta: {
        breadcrumbParents: [...sectionCrumbs("sessions")],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Copy from course in session to another session",
      },
      component: () => import("../views/admin/SessionCourseCopy.vue"),
    },
    {
      name: "AdminSessionExport",
      path: "session-export",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("sessions"),
          { label: "Session list", route: { name: "AdminSessionList" } },
        ],
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Export sessions list",
      },
      component: () => import("../views/admin/SessionExchange.vue"),
    },
    {
      name: "AdminSessionImport",
      path: "session-import",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("sessions"),
          { label: "Session list", route: { name: "AdminSessionList" } },
        ],
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Import sessions list",
      },
      component: () => import("../views/admin/SessionExchange.vue"),
      props: { importMode: true },
    },
    {
      name: "AdminSessionUserImport",
      path: "session-user-import",
      meta: {
        breadcrumbParents: sessionOverviewCrumbs,
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Import users",
      },
      component: () => import("../views/admin/SessionMembershipImport.vue"),
    },
    {
      name: "AdminSessionHrmImport",
      path: "session-hrm-import",
      meta: {
        breadcrumbParents: [
          ...sectionCrumbs("sessions"),
          { label: "Session list", route: { name: "AdminSessionList" } },
        ],
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Import list of HR directors into sessions",
      },
      component: () => import("../views/admin/SessionMembershipImport.vue"),
      props: { hrm: true },
    },
    {
      name: "AdminHrmUsers",
      path: "hrm-users/:userId(\\d+)",
      meta: {
        breadcrumbParents: [...sectionCrumbs("users"), { label: "User list", route: { name: "AdminUserList" } }],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Assign users",
      },
      component: () => import("../views/admin/HrmAssignments.vue"),
    },
    {
      name: "AdminUserHrm",
      path: "user-hrm/:userId(\\d+)",
      meta: {
        breadcrumbParents: (route) => [
          ...sectionCrumbs("users"),
          { label: "User list", route: { name: "AdminUserList" } },
          {
            label: "User information",
            route: { name: "AdminUserInformation", params: { userId: route.params.userId }, query: route.query },
          },
        ],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Assign Human Resources Manager to user",
      },
      component: () => import("../views/admin/HrmAssignments.vue"),
    },
    {
      name: "AdminHrmCourses",
      path: "hrm-courses/:userId(\\d+)",
      meta: {
        breadcrumbParents: [...sectionCrumbs("users"), { label: "User list", route: { name: "AdminUserList" } }],
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Assign courses",
      },
      component: () => import("../views/admin/HrmAssignments.vue"),
    },
    {
      name: "AdminSessionHrm",
      path: "session-hrm/:userId(\\d+)",
      meta: {
        breadcrumbParents: (route) =>
          typeof route.query.id_session === "string" &&
          /^\d+$/.test(route.query.id_session) &&
          Number(route.query.id_session) > 0
            ? sessionOverviewCrumbs(route)
            : [...sectionCrumbs("users"), { label: "User list", route: { name: "AdminUserList" } }],
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Assign sessions",
      },
      component: () => import("../views/admin/SessionHrm.vue"),
    },
    {
      name: "AdminSessionUserCourses",
      path: "session-user-courses",
      meta: {
        breadcrumbParents: sessionOverviewCrumbs,
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit session courses by user",
      },
      component: () => import("../views/admin/SessionUserCourses.vue"),
    },
    {
      name: "AdminSessionCourseList",
      path: "session-course-list",
      meta: {
        breadcrumbParents: sessionOverviewCrumbs,
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Courses in this session",
      },
      component: () => import("../views/admin/SessionCourseList.vue"),
    },
    {
      name: "AdminSessionCourseEdit",
      path: "session-course-edit",
      meta: {
        breadcrumbParents: sessionCourseCrumbs,
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit session course",
      },
      component: () => import("../views/admin/SessionCourseEdit.vue"),
    },
    {
      name: "AdminSessionCourseUsers",
      path: "session-course-users",
      meta: {
        breadcrumbParents: sessionCourseCrumbs,
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Users",
      },
      component: () => import("../views/admin/SessionCourseUsers.vue"),
    },
    {
      name: "AdminSessionCourseEnroll",
      path: "session-course-enroll",
      meta: {
        breadcrumbParents: sessionCourseEnrollmentCrumbs,
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Subscribe users to this session",
      },
      component: () => import("../views/admin/SessionCoursePicker.vue"),
      props: { kind: "enroll" },
    },
    {
      name: "AdminSessionCourseSkills",
      path: "session-course-skills",
      meta: {
        breadcrumbParents: sessionCourseCrumbs,
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Skills",
      },
      component: () => import("../views/admin/SessionCoursePicker.vue"),
      props: { kind: "skills" },
    },
    {
      name: "AdminSessionCategoryList",
      path: "session-categories",
      meta: {
        breadcrumbParents: sessionCategoryCrumbs,
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Sessions categories list",
      },
      component: () => import("../views/admin/SessionCategoryList.vue"),
    },
    {
      name: "AdminSessionCategoryAdd",
      path: "session-category-add",
      meta: {
        breadcrumbParents: sessionCategoryFormCrumbs,
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Add category",
      },
      component: () => import("../views/admin/SessionCategoryForm.vue"),
    },
    {
      name: "AdminSessionCategoryEdit",
      path: "session-category-edit/:id(\\d+)",
      meta: {
        breadcrumbParents: sessionCategoryFormCrumbs,
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Edit session category",
      },
      component: () => import("../views/admin/SessionCategoryForm.vue"),
    },
    {
      name: "AdminSessionCategoryAssign",
      path: "session-category-assign",
      meta: {
        breadcrumbParents: sessionCategoryFormCrumbs,
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Subscription sessions in the category",
      },
      component: () => import("../views/admin/SessionCategoryAssign.vue"),
    },
    {
      name: "AdminSessionList",
      path: "session-list",
      meta: {
        breadcrumbParents: sectionCrumbs("sessions"),
        requiresAdmin: true,
        requiresSessionAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Session list",
      },
      component: () => import("../views/admin/SessionList.vue"),
    },
    {
      name: "AdminUsergroupList",
      path: "usergroups",
      meta: {
        breadcrumbParents: sectionCrumbs("users"),
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Classes",
      },
      component: () => import("../views/admin/UsergroupList.vue"),
    },
    {
      name: "AdminUsergroupPreview",
      path: "usergroups/:id/preview",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Class overview",
        breadcrumbParents: classesCrumbs,
      },
      component: () => import("../views/admin/UsergroupPreview.vue"),
    },
    {
      name: "AdminUsergroupAddUsers",
      path: "usergroups/:id/add-users",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Subscribe users to class",
        breadcrumbParents: classesCrumbs,
      },
      component: () => import("../views/admin/UsergroupAddUsers.vue"),
    },
    {
      name: "AdminUsergroupAddCourses",
      path: "usergroups/:id/add-courses",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Subscribe class to courses",
        breadcrumbParents: classesCrumbs,
      },
      component: () => import("../views/admin/UsergroupAddCourses.vue"),
    },
    {
      name: "AdminUsergroupAddSessions",
      path: "usergroups/:id/add-sessions",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Subscribe class to sessions",
        breadcrumbParents: classesCrumbs,
      },
      component: () => import("../views/admin/UsergroupAddSessions.vue"),
    },
    {
      name: "AdminUsergroupUsers",
      path: "usergroup-users/:id",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Class users",
        breadcrumbParents: classesCrumbs,
      },
      component: () => import("../views/admin/UsergroupUsers.vue"),
    },
    {
      name: "AdminUsergroupImport",
      path: "usergroup-import",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Import class list via CSV",
        breadcrumbParents: classesCrumbs,
      },
      component: () => import("../views/admin/UsergroupImport.vue"),
    },
    {
      name: "AdminUsergroupUserImport",
      path: "usergroup-user-import",
      meta: {
        requiresAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Add users to a class",
        breadcrumbParents: classesCrumbs,
      },
      component: () => import("../views/admin/UsergroupUserImport.vue"),
    },
    {
      name: "AdminMultiUrlList",
      path: "urls",
      meta: {
        requiresGlobalAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Multi URLs",
        breadcrumbParents: sectionCrumbs("platform"),
      },
      component: () => import("../views/admin/MultiUrlList.vue"),
    },
    {
      name: "AccessUrlManage",
      path: "urls/manage",
      meta: {
        requiresGlobalAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Multiple access URL / Branding",
        breadcrumbParents: multiUrlCrumbs,
      },
      component: () => import("../views/accessurl/AccessUrlManage.vue"),
    },
    {
      name: "AccessUrlUsers",
      path: "urls/assign-users",
      meta: {
        requiresGlobalAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Manage users",
        breadcrumbParents: accessUrlCrumbs,
      },
      component: () => import("../views/accessurl/AccessUrlUsers.vue"),
    },
    {
      name: "AccessUrlCourses",
      path: "urls/assign-courses",
      meta: {
        requiresGlobalAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Manage courses",
        breadcrumbParents: accessUrlCrumbs,
      },
      component: () => import("../views/accessurl/AccessUrlCourses.vue"),
    },
    {
      name: "AccessUrlUserGroups",
      path: "urls/assign-usergroups",
      meta: {
        requiresGlobalAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Manage user groups",
        breadcrumbParents: accessUrlCrumbs,
      },
      component: () => import("../views/accessurl/AccessUrlUserGroups.vue"),
    },
    {
      name: "AccessUrlCourseCategories",
      path: "urls/assign-course-categories",
      meta: {
        requiresGlobalAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Manage course categories",
        breadcrumbParents: accessUrlCrumbs,
      },
      component: () => import("../views/accessurl/AccessUrlCourseCategories.vue"),
    },
    {
      name: "AdminMultiUrlUserDetail",
      path: "urls/users/:id(\\d+)",
      meta: {
        requiresGlobalAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "User details",
        breadcrumbParents: multiUrlCrumbs,
      },
      component: () => import("../views/admin/MultiUrlUserDetail.vue"),
    },
    {
      name: "AdminMultiUrlCourseDetail",
      path: "urls/courses/:id(\\d+)",
      meta: {
        requiresGlobalAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Course details",
        breadcrumbParents: multiUrlCrumbs,
      },
      component: () => import("../views/admin/MultiUrlCourseDetail.vue"),
    },
  ],
}
