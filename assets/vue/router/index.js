import { createRouter, createWebHistory } from "vue-router"
import NProgress from "nprogress"
import adminRoutes from "./admin"
import sessionAdminRoutes from "./sessionAdmin"
import courseRoutes from "./course"
import accountRoutes from "./account"
import personalFileRoutes from "./personalfile"
import messageRoutes from "./message"
import userRoutes from "./user"
import userGroupRoutes from "./usergroup"
import userRelUserRoutes from "./userreluser"
import calendarEventRoutes from "./ccalendarevent"
import toolIntroRoutes from "./ctoolintro"
import pageRoutes from "./page"
import pageLayoutRoutes from "./pageLayout"
import publicPageRoutes from "./publicPage"
import socialNetworkRoutes from "./social"
import fileManagerRoutes from "./filemanager"
import skillRoutes from "./skill"
import accessUrlRoutes from "./accessurl"
import branchRoutes from "./branch"
import roomRoutes from "./room"
import buycoursesRoutes from "./buycourses"
import documents from "./documents"
import assignments from "./assignments"
import links from "./links"
import forum from "./forum"
import survey from "./survey"
import exercise from "./exercise"
import gradebook from "./gradebook"
import courseDescription from "./courseDescription"
import courseInvitation from "./courseInvitation"
import notebook from "./notebook"
import portfolio from "./portfolio"
import wiki from "./wiki"
import courseProgress from "./courseProgress"
import courseSettings from "./courseSettings"
import courseReporting from "./courseReporting"
import studentSuccess from "./studentSuccess"
import globalReporting from "./globalReporting"
import courseUser from "./courseUser"
import courseSession from "./courseSession"
import myClass from "./myClass"
import announcement from "./announcement"
import ticket from "./ticket"
import welfare from "./welfare"
import glossary from "./glossary"
import attendance from "./attendance"
import lpRoutes from "./lp"
import toolboxRoutes from "./toolbox"
import teamsRoutes from "./teams"
import dropboxRoutes from "./dropbox"
import blogRoutes from "./blog"
import blogAdminRoute from "./blogAdmin"
import courseMaintenanceRoute from "./coursemaintenance"
import catalogue from "./catalogue"
import sessionSubscription from "./sessionSubscription"
import CourseHome from "../views/course/CourseHome.vue"
import MyCourseList from "../views/user/courses/List.vue"
import MySessionList from "../views/user/sessions/SessionsCurrent.vue"
import MySessionListPast from "../views/user/sessions/SessionsPast.vue"
import MySessionListUpcoming from "../views/user/sessions/SessionsUpcoming.vue"
import MyCoursesLayout from "../layouts/MyCourses.vue"
import AppIndex from "../pages/AppIndex.vue"
import CustomAppIndex from "../../../var/vue_templates/pages/AppIndex.vue"
import Home from "../pages/Home.vue"
import Login from "../pages/Login.vue"
import Faq from "../pages/Faq.vue"
import Demo from "../pages/Demo.vue"
import { useCidReqStore } from "../store/cidReq"
import { useCourseSettings } from "../store/courseSettingStore"
import { useSecurityStore } from "../store/securityStore"
import { usePlatformConfig } from "../store/platformConfig"
import courseService from "../services/courseService"
import { checkIsAllowedToEdit, prefetchIsAllowedToEdit } from "../composables/userPermissions"
import securityService from "../services/securityService"
import globalReportingService from "../services/globalReportingService"
import { customVueTemplateEnabled } from "../config/env"
import { resolveCourseIdFromRoute } from "../utils/courseContext"
import { getLpExerciseFrameContext, readLpExerciseParentContext } from "../utils/lpExerciseEmbedding"

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

// Parses an internal (same-origin) URL and appends the course context
// (cid, and sid when present) without overriding params already there.
// Returns an origin-relative URL, or null for external/malformed URLs —
// the result is assigned to window.location.href, so rejecting foreign
// origins here is the open-redirect defense.
function appendCourseContext(url, courseId, sessionId) {
  if (!url || typeof url !== "string") {
    return null
  }

  let parsedUrl

  try {
    parsedUrl = new URL(url, window.location.origin)
  } catch {
    return null
  }

  if (parsedUrl.origin !== window.location.origin) {
    return null
  }

  if (!parsedUrl.searchParams.has("cid")) {
    parsedUrl.searchParams.set("cid", courseId)
  }

  if (sessionId && !parsedUrl.searchParams.has("sid")) {
    parsedUrl.searchParams.set("sid", sessionId)
  }

  return parsedUrl.pathname + parsedUrl.search + parsedUrl.hash
}

function isForumCourseTool(tool) {
  const title = String(tool?.title || tool?.tool?.title || "").toLowerCase()

  return title === "forum"
}

function buildForumToolUrlFromResourceNode(tool, courseId, sessionId) {
  const nodeId = parseInt(tool?.resourceNode?.id || tool?.resourceNodeId || 0)

  if (!nodeId) {
    return null
  }

  const query = new URLSearchParams({ cid: String(courseId) })

  if (sessionId) {
    query.set("sid", String(sessionId))
  }

  return `/resources/forum/${nodeId}/?${query.toString()}`
}

async function resolveForumAutoLaunchUrl(courseId, sessionId, course) {
  try {
    const cTools = await courseService.loadCTools(courseId, sessionId || 0)
    const forumTool = Array.isArray(cTools) ? cTools.find(isForumCourseTool) : null

    if (forumTool) {
      const toolUrl = appendCourseContext(forumTool.url, courseId, sessionId)

      if (toolUrl && !toolUrl.includes("/main/forum/")) {
        return toolUrl
      }

      const resourceNodeUrl = buildForumToolUrlFromResourceNode(forumTool, courseId, sessionId)

      if (resourceNodeUrl) {
        return resourceNodeUrl
      }
    }
  } catch (error) {
    console.error("[CourseHome] Failed to resolve forum tool URL", error)
  }

  const courseResourceNodeUrl = buildForumToolUrlFromResourceNode(
    { resourceNode: course?.resourceNode },
    courseId,
    sessionId,
  )

  if (courseResourceNodeUrl) {
    return courseResourceNodeUrl
  }

  return null
}

/**
 * Applies "page-*" marker classes on both the DOM marker and the <body>.
 * This keeps stable theming hooks during SPA navigation (issue #6047).
 *
 * Note: Twig/PageHelper already sets initial classes on first load. This only syncs on route changes.
 */
function applyPageTypeClasses(classes) {
  const marker = document.querySelector(".page-marker")
  const body = document.body

  const clearPageClasses = (el) => {
    if (!el) {
      return
    }

    ;[...el.classList].forEach((c) => {
      if (c.startsWith("page-")) el.classList.remove(c)
    })
  }

  clearPageClasses(marker)
  clearPageClasses(body)
  ;(classes || []).forEach((c) => {
    if (!c || typeof c !== "string") {
      return
    }

    if (marker) {
      marker.classList.add(c)
    }

    body.classList.add(c)
  })
}

/**
 * Derives stable page marker classes from the current route.
 * We intentionally avoid hardcoding all routes. PageHelper handles legacy PHP pages.
 *
 * @returns {string[]}
 */
function derivePageTypeClasses(to) {
  const p = String(to?.path || "/")

  // Canonical aliases requested by the issue
  if (p === "/" || p.startsWith("/home")) {
    return ["page-home"]
  }

  if (p.startsWith("/courses")) {
    return ["page-my-courses"]
  }

  if (p.startsWith("/catalogue")) {
    return ["page-catalogue"]
  }

  if (p.startsWith("/social")) {
    return ["page-social"]
  }

  if (p.startsWith("/account")) {
    return ["page-account-security"]
  }

  if (p.startsWith("/admin-dashboard")) {
    return ["page-administration-session"]
  }

  if (p.startsWith("/admin")) {
    return ["page-administration", "page-administration-platform"]
  }

  if (p.startsWith("/reporting")) {
    return ["page-reporting"]
  }

  if (p.startsWith("/tracking")) {
    return ["page-tracking"]
  }

  // Vue "resources" module routes -> optional tool markers (documents, lp, attendance, etc.)
  if (p.startsWith("/resources/")) {
    const segs = p.split("/").filter(Boolean) // ["resources", "<tool>", ...]
    const tool = segs[1] || "generic"
    const toolSlug = tool.replace(/[^a-z0-9\-_]+/gi, "-").toLowerCase()

    return ["page-tool", `page-tool-${toolSlug}`]
  }

  // Generic fallback: page-<first segment>
  const seg0 = p.split("/").filter(Boolean)[0] || "generic"

  return [`page-${seg0.replace(/[^a-z0-9\-_]+/gi, "-").toLowerCase()}`]
}

// ---------------------------------------------------------------------------
// CourseHome route guard
// ---------------------------------------------------------------------------

/**
 * Handles legal redirect, course/settings loading, and auto-launch logic
 * before the CourseHome component mounts.
 *
 * Runs as beforeEnter (before beforeResolve), so cidReq is not yet populated.
 * setCourseAndSessionById is called here to load course + settings in one shot;
 * the beforeResolve call becomes a no-op thanks to cidReq's same-course guard.
 */
async function courseHomeBeforeEnter(to) {
  const courseId = parseInt(to.params.id)
  const sessionId = parseInt(to.query?.sid ?? 0) || 0
  const autoLaunchKey = `course_autolaunch_${courseId}`

  if (sessionStorage.getItem(autoLaunchKey) === "true") {
    return true
  }

  try {
    // These requests only need the course and session ids: they start together instead of one after the other.
    // The server refuses the course requests while an agreement or a password is pending, so starting them before
    // the answer of checkLegal reveals nothing; the redirect is still decided before the page is shown.
    const cidReqStore = useCidReqStore()
    const checkPromise = courseService.checkLegal(courseId, sessionId)
    const coursePromise = cidReqStore.setCourseAndSessionById(courseId, sessionId)
    // The permission this guard needs, and the one CourseHome and its tools read.
    void prefetchIsAllowedToEdit({ tutor: true, coach: true, sessionCoach: true }, courseId, sessionId)
    void prefetchIsAllowedToEdit({}, courseId, sessionId)
    prefetchCourseContextRoles(courseId, sessionId, 0)

    const check = await checkPromise

    if (check.redirect) {
      window.location.href = check.url

      return false
    }

    await coursePromise

    if (!cidReqStore.course) {
      return false
    }

    const isAllowedToEdit = await checkIsAllowedToEdit(true, true, true)

    if (isAllowedToEdit) {
      return true
    }

    const courseSettingsStore = useCourseSettings()
    const sid = sessionId ? `&sid=${sessionId}` : ""
    const courseContextQuery = {
      cid: courseId,
      sid: sessionId || 0,
      gid: 0,
    }

    // Document auto-launch
    const documentAutoLaunch = parseInt(courseSettingsStore.getSetting("enable_document_auto_launch"), 10) || 0

    if (documentAutoLaunch === 1 && cidReqStore.course?.resourceNode?.id) {
      sessionStorage.setItem(autoLaunchKey, "true")
      window.location.href = `/resources/document/${cidReqStore.course.resourceNode.id}/?cid=${courseId}` + sid

      return false
    }

    // Exercise auto-launch
    const exerciseAutoLaunch = parseInt(courseSettingsStore.getSetting("enable_exercise_auto_launch"), 10) || 0
    const exerciseResourceNodeId = cidReqStore.course?.resourceNode?.id

    if (exerciseAutoLaunch === 2 && exerciseResourceNodeId) {
      sessionStorage.setItem(autoLaunchKey, "true")

      return {
        name: "ExerciseList",
        params: { node: exerciseResourceNodeId },
        query: courseContextQuery,
      }
    } else if (exerciseAutoLaunch === 1) {
      const exerciseId = await courseService.getAutoLaunchExerciseId(courseId, sessionId)

      if (exerciseId && exerciseResourceNodeId) {
        sessionStorage.setItem(autoLaunchKey, "true")

        return {
          name: "ExerciseOverview",
          params: { node: exerciseResourceNodeId, exerciseId },
          query: courseContextQuery,
        }
      }
    }

    // Learning path auto-launch
    const lpAutoLaunch = parseInt(courseSettingsStore.getSetting("enable_lp_auto_launch"), 10) || 0
    const learningPathNodeId = Number(cidReqStore.course?.resourceNode?.id || 0)

    if (lpAutoLaunch === 2 && learningPathNodeId > 0) {
      sessionStorage.setItem(autoLaunchKey, "true")
      window.location.href = `/resources/lp/${learningPathNodeId}?cid=${courseId}` + sid

      return false
    } else if (lpAutoLaunch === 1 && learningPathNodeId > 0) {
      const lpId = await courseService.getAutoLaunchLPId(courseId, sessionId)

      if (lpId) {
        sessionStorage.setItem(autoLaunchKey, "true")
        window.location.href =
          `/resources/lp/${learningPathNodeId}/${lpId}/runtime?cid=${courseId}&isStudentView=true` + sid

        return false
      }
    }

    // Forum auto-launch
    const forumAutoLaunch = parseInt(courseSettingsStore.getSetting("enable_forum_auto_launch"), 10) || 0

    if (forumAutoLaunch === 1) {
      const forumAutoLaunchUrl = await resolveForumAutoLaunchUrl(courseId, sessionId, cidReqStore.course)

      if (forumAutoLaunchUrl) {
        sessionStorage.setItem(autoLaunchKey, "true")
        window.location.href = forumAutoLaunchUrl

        return false
      }

      console.warn("[CourseHome] Forum auto-launch is enabled but the Vue forum URL could not be resolved.")
    }
  } catch (error) {
    console.error("Error during CourseHome route guard:", error)
  }

  return true
}

// ---------------------------------------------------------------------------
// Router
// ---------------------------------------------------------------------------

const router = createRouter({
  history: createWebHistory(),
  routes: [
    {
      path: "/",
      name: "Index",
      component: customVueTemplateEnabled ? CustomAppIndex : AppIndex,
      meta: {
        requiresAuth: false,
        showBreadcrumb: false,
      },
    },
    {
      // The home page offering only the authentication method that declares this route in authentication.yaml.
      // Static paths always win over this one, and the server answers 404 for a route nobody declared.
      path: "/:loginRoute([A-Za-z0-9_-]+)",
      name: "AuthenticationLoginRoute",
      component: customVueTemplateEnabled ? CustomAppIndex : AppIndex,
      meta: {
        requiresAuth: false,
        showBreadcrumb: false,
      },
    },
    {
      path: "/resources/accessurl/:id/delete",
      name: "AccessUrlDelete",
      component: () => import("../views/accessurl/DeleteAccessUrl.vue"),
      props: (route) => ({ id: Number(route.params.id) }),
      meta: {
        requiresGlobalAdmin: true,
        showBreadcrumb: true,
        breadcrumb: "Delete access",
        breadcrumbParents: [
          { label: "Administration", route: { name: "AdminIndex" } },
          { label: "Multiple access URL / Branding", route: { name: "AccessUrlManage" } },
        ],
      },
    },
    {
      path: "/home",
      name: "Home",
      component: Home,
      meta: {
        requiresAuth: true,
      },
    },
    {
      path: "/login",
      name: "Login",
      component: Login,
      meta: {
        layout: "Empty",
        showBreadcrumb: false,
      },
    },
    {
      path: "/lost-password",
      name: "LostPassword",
      component: () => import("../views/auth/LostPassword.vue"),
      meta: {
        requiresAuth: false,
        showBreadcrumb: false,
      },
    },
    {
      path: "/register",
      name: "Register",
      component: () => import("../views/auth/RegisterForm.vue"),
      // Normal layout (logo and top bar); an embedding page can ask for none with ?hide_headers.
      beforeEnter: (to) => {
        to.meta.hideGlobalUi = undefined !== to.query.hide_headers
        to.meta.emptyLayout = undefined !== to.query.hide_headers
      },
      meta: {
        requiresAuth: false,
        showBreadcrumb: false,
      },
    },
    {
      path: "/faq",
      name: "Faq",
      component: Faq,
      meta: {
        requiresAuth: false,
        showBreadcrumb: false,
      },
    },
    {
      path: "/demo",
      name: "Demo",
      component: Demo,
      meta: {
        requiresAuth: false,
        showBreadcrumb: false,
      },
    },
    {
      path: "/course/:id/home",
      name: "CourseHome",
      component: CourseHome,
      meta: {
        breadcrumb: "Course home",
      },
      beforeEnter: courseHomeBeforeEnter,
    },
    {
      path: "/ai/course/:id/analyzer",
      name: "AiCourseAnalyzer",
      // The page body is rendered by Symfony/Twig and moved into the DashboardLayout slot by App.vue.
      // This empty route component only registers the URL in Vue Router so the shared course context
      // and breadcrumb mechanisms can treat it like the other course tools.
      component: { render: () => null },
      meta: {
        requiresAuth: true,
        requiresCourseContext: true,
        showBreadcrumb: true,
        preserveLegacyContent: true,
        breadcrumb: "AI analyzer",
      },
    },
    {
      path: "/ai/document-recommendations",
      name: "AiDocumentRecommendationHistory",
      // Symfony renders the page; Vue provides the shared course layout and breadcrumb.
      component: { render: () => null },
      meta: {
        requiresAuth: true,
        requiresCourseContext: true,
        showBreadcrumb: true,
        preserveLegacyContent: true,
        breadcrumb: "AI recommendations and change history",
      },
    },
    {
      path: "/ai/document-recommendations/:id",
      name: "AiDocumentRecommendationReview",
      // Symfony renders the page; Vue provides the shared course layout and breadcrumb.
      component: { render: () => null },
      meta: {
        requiresAuth: true,
        requiresCourseContext: true,
        showBreadcrumb: true,
        preserveLegacyContent: true,
        breadcrumb: "Review AI document changes",
      },
    },
    {
      path: "/courses",
      component: MyCoursesLayout,
      children: [
        {
          path: "",
          name: "MyCourses",
          component: MyCourseList,
          meta: { requiresAuth: true },
        },
        {
          path: "assignments/pending",
          name: "AssignmentPendingList",
          component: () => import("../views/assignments/AssignmentPendingList.vue"),
          meta: {
            requiresAuth: true,
            showBreadcrumb: true,
            breadcrumb: "Pending assignments",
          },
        },
        {
          path: "exercise/pending-attempts",
          name: "ExercisePendingAttempts",
          component: () => import("../views/exercise/ExercisePendingAttemptsView.vue"),
          meta: {
            requiresAuth: true,
            showBreadcrumb: true,
            breadcrumb: "Pending attempts",
          },
        },
        {
          path: "exercise/global-report",
          name: "ExerciseGlobalReport",
          component: () => import("../views/exercise/ExerciseGlobalReportView.vue"),
          meta: {
            requiresAuth: true,
            showBreadcrumb: true,
            breadcrumb: "Exercises global report",
          },
        },
      ],
    },
    {
      path: "/sessions",
      component: MySessionList,
      children: [
        {
          path: "/sessions",
          name: "MySessions",
          component: MySessionList,
          meta: { requiresAuth: true },
        },
      ],
    },
    {
      path: "/sessions/:id(\\d+)",
      name: "SessionHome",
      component: () => import("../views/user/sessions/SessionHome.vue"),
      meta: {
        requiresAuth: true,
        showBreadcrumb: true,
        breadcrumb: "Session",
        breadcrumbParents: [{ label: "My sessions", route: { name: "MySessions" } }],
      },
    },
    {
      path: "/sessions/past",
      name: "MySessionsPast",
      component: MySessionListPast,
      meta: { requiresAuth: true },
    },
    {
      path: "/sessions/upcoming",
      name: "MySessionsUpcoming",
      component: MySessionListUpcoming,
      meta: { requiresAuth: true },
    },
    {
      path: "/survey/pending",
      name: "SurveyPending",
      component: () => import("../views/survey/SurveyPendingView.vue"),
      meta: {
        requiresAuth: true,
        showBreadcrumb: true,
        breadcrumb: "Pending surveys",
      },
    },
    {
      path: "/my-certificates",
      name: "MyCertificates",
      component: () => import("../views/gradebook/MyCertificatesView.vue"),
      meta: {
        requiresAuth: true,
        showBreadcrumb: true,
        breadcrumb: "My certificates",
      },
    },
    {
      path: "/transcript",
      name: "Transcript",
      component: () => import("../views/gradebook/TranscriptView.vue"),
      meta: {
        requiresAuth: true,
        showBreadcrumb: true,
        breadcrumb: "Transcript",
      },
    },
    {
      path: "/certificates/search",
      name: "CertificateSearch",
      component: () => import("../views/gradebook/CertificateSearchView.vue"),
      meta: {
        showBreadcrumb: true,
        breadcrumb: "Search certificates",
      },
    },
    fileManagerRoutes,
    ...portfolio,
    {
      path: "/social/request-linking",
      name: "RequestStudentLinking",
      component: () => import("../views/social/RequestStudentLinking.vue"),
      meta: {
        requiresAuth: true,
        requiresHR: true,
        showBreadcrumb: true,
        breadcrumb: "Request linking to student",
        breadcrumbParents: [{ label: "Home", route: { name: "Home" } }],
      },
    },
    socialNetworkRoutes,
    catalogue,
    sessionSubscription,
    {
      // Outside the module above: the signed link of a student boss needs no login.
      path: "/session-subscription/decide/:id(\\d+)",
      name: "SessionSubscriptionDecision",
      component: () => import("../views/sessionsubscription/SubscriptionDecision.vue"),
    },
    adminRoutes,
    courseRoutes,
    documents,
    assignments,
    links,
    forum,
    survey,
    exercise,
    gradebook,
    courseDescription,
    courseInvitation,
    notebook,
    wiki,
    courseProgress,
    courseSettings,
    courseReporting,
    studentSuccess,
    globalReporting,
    courseUser,
    courseSession,
    myClass,
    announcement,
    ticket,
    welfare,
    glossary,
    attendance,
    lpRoutes,
    toolboxRoutes,
    ...teamsRoutes,
    dropboxRoutes,
    blogRoutes,
    blogAdminRoute,
    courseMaintenanceRoute,
    accountRoutes,
    personalFileRoutes,
    messageRoutes,
    userRoutes,
    userGroupRoutes,
    userRelUserRoutes,
    calendarEventRoutes,
    toolIntroRoutes,
    pageRoutes,
    pageLayoutRoutes,
    publicPageRoutes,
    skillRoutes,
    {
      // The public page of an issued badge, which the learner shares.
      path: "/badge/:issueId(\\d+)",
      name: "IssuedBadge",
      component: () => import("../views/skill/IssuedBadges.vue"),
      meta: { requiresAuth: false, showBreadcrumb: false },
    },
    {
      path: "/badge/:skillId(\\d+)/user/:userId(\\d+)",
      alias: "/skill/:skillId(\\d+)/user/:userId(\\d+)",
      name: "IssuedBadges",
      component: () => import("../views/skill/IssuedBadges.vue"),
      meta: { requiresAuth: true, showBreadcrumb: true, breadcrumb: "Issued badge information" },
    },
    sessionAdminRoutes,
    accessUrlRoutes,
    branchRoutes,
    roomRoutes,
    buycoursesRoutes,
  ],
  scrollBehavior(to, from, savedPosition) {
    if (savedPosition) {
      return savedPosition
    }

    if (to.hash) {
      return { el: to.hash }
    }

    return { top: 0 }
  },
})

// ---------------------------------------------------------------------------
// Route loading indicator
// ---------------------------------------------------------------------------

NProgress.configure({
  showSpinner: false,
  trickleSpeed: 120,
})

const loadingTitlePrefix = "⏳ "
let previousDocumentTitle = null

function startRouteLoading() {
  NProgress.start()
  document.body.classList.add("cursor-wait")

  if (null === previousDocumentTitle) {
    previousDocumentTitle = document.title

    if (!document.title.startsWith(loadingTitlePrefix)) {
      document.title = loadingTitlePrefix + (document.title || "Loading")
    }
  }
}

function stopRouteLoading() {
  NProgress.done()
  document.body.classList.remove("cursor-wait")

  if (null !== previousDocumentTitle) {
    const currentTitle = document.title
    const expectedLoadingTitle = loadingTitlePrefix + previousDocumentTitle

    if (currentTitle === expectedLoadingTitle || currentTitle.startsWith(loadingTitlePrefix)) {
      document.title = previousDocumentTitle
    }

    previousDocumentTitle = null
  }
}

router.onError(() => {
  stopRouteLoading()
})

// ---------------------------------------------------------------------------
// Guards — in lifecycle order: beforeEach → beforeResolve → afterEach
// ---------------------------------------------------------------------------

// A fresh session check already resolves the contextual roles. Keep that
// response for this navigation only; never trust roles from the parent frame.
const lpExerciseSessionChecks = new WeakMap()

router.beforeEach(async (to, from, next) => {
  startRouteLoading()

  usePlatformConfig().setActiveLoginRoute("AuthenticationLoginRoute" === to.name ? to.params.loginRoute : null)

  const securityStore = useSecurityStore()
  const preservedParams = ["origin"]
  const mergedQuery = { ...to.query }

  let shouldRedirect = false

  for (const key of preservedParams) {
    if (from.query[key] && !to.query[key]) {
      mergedQuery[key] = from.query[key]
      shouldRedirect = true
    }
  }

  if (shouldRedirect) {
    next({ ...to, query: mergedQuery })

    return
  }

  const cid = resolveCourseIdFromRoute(to)

  if (!cid) {
    Object.keys(sessionStorage)
      .filter((k) => k.startsWith("course_autolaunch_"))
      .forEach((k) => sessionStorage.removeItem(k))
  }

  // Determine what the route requires
  const allowsAnonymousAccess = to.matched.some((record) => record.meta?.allowAnonymousAccess === true)
  const needsAuth = to.matched.some((record) => record.meta?.requiresAuth === true)
  const wantsAdmin = to.matched.some((record) => record.meta?.requiresAdmin === true)
  const wantsGlobalAdmin = to.matched.some((record) => record.meta?.requiresGlobalAdmin === true)
  const wantsSessionAdmin = to.matched.some((record) => record.meta?.requiresSessionAdmin === true)
  const wantsHR = to.matched.some((record) => record.meta?.requiresHR === true)
  const wantsQuestionManager = to.matched.some((record) => record.meta?.requiresQuestionManager === true)

  const mustBeLogged =
    !allowsAnonymousAccess &&
    (needsAuth || wantsAdmin || wantsGlobalAdmin || wantsSessionAdmin || wantsHR || wantsQuestionManager)

  if (mustBeLogged && !securityStore.isLoading) {
    // force:true - a protected route needs a real answer from the server,
    // not the client's not-yet-hydrated guess (see securityStore.checkSession).
    const response = await securityStore.checkSession(
      {
        cid,
        sid: parseInt(to.query?.sid ?? 0) || 0,
        gid: parseInt(to.query?.gid ?? 0) || 0,
      },
      { force: true },
    )

    if (
      response?.isAuthenticated &&
      Array.isArray(response.contextRoles) &&
      getLpExerciseFrameContext(to.fullPath, window)
    ) {
      lpExerciseSessionChecks.set(to, response.contextRoles)
    }
  }

  // If user must be logged but is not, send to login
  if (mustBeLogged && !securityStore.isAuthenticated) {
    sessionStorage.clear()
    next({ path: "/login", query: { redirect: to.fullPath } })

    return
  }

  // Role-based access control: admin / global-admin / session-admin / HR / question manager
  if (wantsAdmin || wantsGlobalAdmin || wantsSessionAdmin || wantsHR || wantsQuestionManager) {
    let allowed = true

    if (wantsGlobalAdmin) {
      // Only global admins (ROLE_GLOBAL_ADMIN), e.g. the Multi URLs dashboard.
      // A plain ROLE_ADMIN is not enough here, unlike requiresAdmin/isAdmin below.
      allowed = securityStore.isGranted("ROLE_GLOBAL_ADMIN")
    } else if (wantsAdmin && wantsSessionAdmin) {
      // Route can be accessed by platform admins OR session admins
      allowed = securityStore.isGranted("ROLE_SESSION_MANAGER")
    } else if (wantsAdmin && wantsHR) {
      // Route can be accessed by platform admins OR HR users
      allowed = !!securityStore.isAdmin || !!securityStore.isHRM
    } else if (wantsAdmin) {
      // Only platform admins
      allowed = !!securityStore.isAdmin
    } else if (wantsSessionAdmin) {
      // Only session admins
      allowed = !!securityStore.isSessionAdmin
    } else if (wantsHR) {
      // Only HR users
      allowed = !!securityStore.isHRM
    } else if (wantsQuestionManager) {
      // Platform administrators and dedicated question managers.
      allowed = !!securityStore.isAdmin || securityStore.isGranted("ROLE_QUESTION_MANAGER")
    }

    if (!allowed) {
      // Authenticated but not enough privileges
      next({ name: "Home", replace: true })

      return
    }
  }

  // Resolve the global reporting landing page before mounting the Overview component.
  // This prevents users without global-report access from briefly seeing the overview UI
  // while its component waits for the dashboard API response and redirects afterwards.
  // Uses the cheap /landing endpoint (context/settings only) rather than /dashboard, which
  // also computes expensive followed-user and generic-metrics queries the Overview page
  // needs to display but the redirect decision itself never depends on. The full dashboard
  // fetch is still kicked off here (not awaited) so it's already in flight, memoized, and
  // ready for the Overview component's own (spinner-backed) load by the time it mounts.
  if (to.name === "GlobalReportingOverview") {
    globalReportingService.getDashboard(true).catch(() => {})

    try {
      const landing = await globalReportingService.getLanding()

      if (landing.redirectUrl && landing.redirectUrl !== "/reporting") {
        next({ path: landing.redirectUrl, replace: true })

        return
      }
    } catch (error) {
      console.error("[Router] Failed to resolve the global reporting landing page", error)
    }
  }

  // Course-context guard: routes flagged with requiresCourseContext need a cid
  // (query param, or path param on CourseHome — see utils/courseContext.js).
  // sid/gid stay optional. Blocking here, before beforeResolve, keeps the
  // cidReq store from being fed a course-less context.
  const requiresCourseContext = to.matched.some((record) => record.meta?.requiresCourseContext === true)

  if (requiresCourseContext && !cid) {
    next({ name: "Home", replace: true })

    return
  }

  // Feature-flag guard: platform.allow_my_files
  const requiresMyFiles = to.matched.some((record) => record.meta?.requiresMyFiles === true)

  if (requiresMyFiles) {
    const platformConfigStore = usePlatformConfig()

    if (null === platformConfigStore.getSetting("platform.allow_my_files")) {
      await platformConfigStore.initialize()
    }

    if ("false" === platformConfigStore.getSetting("platform.allow_my_files")) {
      next({ name: "Home", replace: true })

      return
    }
  }

  // Public route or user is allowed
  next()
})

// Tracks the last course context for which contextual roles were loaded, so we
// skip the backend round-trip when navigating between tools of the same course.
let lastCourseContextKey = null

// Context roles requested by a guard that runs before beforeResolve (the course home), keyed by "cid:sid:gid", so
// that they load next to the course instead of after it. beforeResolve takes the promise once.
const prefetchedContextRoles = new Map()

function prefetchCourseContextRoles(cid, sid, gid) {
  const key = `${cid}:${sid}:${gid}`

  if (key === lastCourseContextKey) {
    return
  }

  prefetchedContextRoles.set(
    key,
    securityService.getCourseContextRoles({ cid, sid, gid }).catch(() => null),
  )
}

router.beforeResolve(async (to) => {
  const cidReqStore = useCidReqStore()
  const securityStore = useSecurityStore()

  const cid = resolveCourseIdFromRoute(to)
  const sid = parseInt(to.query?.sid ?? 0) || 0
  const gid = parseInt(to.query?.gid ?? 0) || 0

  if (!cid) {
    // Leaving the course context resets both the cid and the contextual roles,
    // keeping the personal/global roles intact.
    cidReqStore.resetCid()
    securityStore.setContextRoles([])
    lastCourseContextKey = ""

    return
  }

  const freshRoles = lpExerciseSessionChecks.get(to)
  lpExerciseSessionChecks.delete(to)

  if (freshRoles) {
    securityStore.setContextRoles(freshRoles)
  }

  // Course and session resources plus course settings are already available in
  // the native LP parent. Reuse them only after fresh server authentication,
  // with the exact same context and user; otherwise keep the normal requests.
  const snapshot = freshRoles && readLpExerciseParentContext(to.fullPath, window, securityStore.user)
  if (!snapshot || !cidReqStore.restoreLpExerciseContext(snapshot, cid, sid)) {
    await cidReqStore.setCourseAndSessionById(cid, sid)
  }

  // Skip the backend round-trip when navigating between tools of the same course.
  const courseContextKey = `${cid}:${sid}:${gid}`

  const prefetchedRoles = prefetchedContextRoles.get(courseContextKey)
  prefetchedContextRoles.clear()

  if (courseContextKey === lastCourseContextKey) {
    return
  }

  lastCourseContextKey = courseContextKey

  // The backend (CourseAccessResolver) is the single source of truth for the
  // ROLE_CURRENT_COURSE_* roles; replace the contextual roles with its result.
  try {
    const roles =
      freshRoles ?? (await prefetchedRoles) ?? (await securityService.getCourseContextRoles({ cid, sid, gid }))

    securityStore.setContextRoles(roles)
  } catch (error) {
    console.error("[Router] Failed to load course context roles", error)
    securityStore.setContextRoles([])
  }
})

router.afterEach((to) => {
  // Always remove the loading indicator.
  stopRouteLoading()

  // Keep page marker classes in sync for SPA navigation.
  // This is required because Twig/PageHelper does not run on client-side route changes.
  try {
    applyPageTypeClasses(derivePageTypeClasses(to))
  } catch (e) {
    // Never block navigation because of marker updates.
    console.error("Error applying page marker classes:", e)
  }
})

export default router
