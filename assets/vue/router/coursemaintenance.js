import { useCidReqStore } from "../store/cidReq"
import { useSecurityStore } from "../store/securityStore"
import { usePlatformConfig } from "../store/platformConfig"
import securityService from "../services/securityService"
import { checkIsAllowedToEdit } from "../composables/userPermissions"

/**
 * Resolve what the current user may do in Course Maintenance for the course context of the route.
 *
 * Runs from beforeEnter (before beforeResolve), so it loads the course context and its contextual
 * roles first. Mirrors the backend gates: the maintenance tabs need ROLE_CURRENT_COURSE_TEACHER
 * (CourseMaintenanceController); the copy to another session needs ROLE_CURRENT_COURSE_SESSION_TEACHER
 * and the session.allow_session_course_copy_for_teachers setting (SessionCourseCopyController).
 *
 * @param {import('vue-router').RouteLocationNormalized} to
 * @returns {Promise<{courseId: number, sessionId: number, isTeacher: boolean, canCopyToSession: boolean}|null>}
 */
async function resolveMaintenanceAccess(to) {
  const courseId = parseInt(to.query?.cid ?? 0)
  const sessionId = parseInt(to.query?.sid ?? 0)

  if (!courseId) {
    return null
  }

  const cidReqStore = useCidReqStore()
  await cidReqStore.setCourseAndSessionById(courseId, sessionId)

  if (!cidReqStore.course) {
    return null
  }

  const securityStore = useSecurityStore()
  securityStore.setContextRoles(await securityService.getCourseContextRoles({ cid: courseId, sid: sessionId }))

  const isAllowedToEdit = await checkIsAllowedToEdit()
  const isCopyEnabled = "true" === usePlatformConfig().getSetting("session.allow_session_course_copy_for_teachers")

  return {
    courseId,
    sessionId,
    isTeacher: isAllowedToEdit && securityStore.isCurrentCourseTeacher,
    canCopyToSession: isAllowedToEdit && sessionId > 0 && isCopyEnabled && securityStore.isCurrentCourseSessionTeacher,
  }
}

/**
 * Route back to the course home of the given context.
 * @param {number} courseId
 * @param {number} sessionId
 * @returns {import('vue-router').RouteLocationRaw}
 */
function courseHomeRoute(courseId, sessionId) {
  return { name: "CourseHome", params: { id: courseId }, query: sessionId ? { sid: sessionId } : {} }
}

/**
 * Course Maintenance is a teacher-only course tool (admin category): students and teachers of other
 * courses must not reach its pages. A session coach allowed to copy the course to another session is
 * sent to that page instead, as the 1.11.x coach maintenance page only offered that action.
 *
 * @param {import('vue-router').RouteLocationNormalized} to
 * @returns {Promise<boolean|import('vue-router').RouteLocationRaw>}
 */
async function courseMaintenanceBeforeEnter(to) {
  const access = await resolveMaintenanceAccess(to)

  if (!access) {
    return { name: "Home", replace: true }
  }

  if (access.isTeacher) {
    return true
  }

  if (access.canCopyToSession) {
    return { name: "CMSessionCopy", params: to.params, query: to.query, replace: true }
  }

  return courseHomeRoute(access.courseId, access.sessionId)
}

/**
 * Copy of the session course to another session: session coaches (and admins) inside a session,
 * when the platform setting allows it.
 *
 * @param {import('vue-router').RouteLocationNormalized} to
 * @returns {Promise<boolean|import('vue-router').RouteLocationRaw>}
 */
async function sessionCopyBeforeEnter(to) {
  const access = await resolveMaintenanceAccess(to)

  if (!access) {
    return { name: "Home", replace: true }
  }

  return access.canCopyToSession ? true : courseHomeRoute(access.courseId, access.sessionId)
}

export default {
  path: "/resources/course_maintenance/:node(\\d+)",
  meta: { requiresAuth: true, showBreadcrumb: true, breadcrumb: "Course maintenance" },
  name: "course_maintenance",
  component: () => import("../components/coursemaintenance/CourseMaintenanceLayout.vue"),
  redirect: (to) => ({ name: "CMImportBackup", params: to.params, query: to.query }),
  children: [
    {
      name: "CMImportBackup",
      path: "import",
      beforeEnter: courseMaintenanceBeforeEnter,
      component: () => import("../views/coursemaintenance/ImportBackup.vue"),
      meta: { breadcrumb: "Import backup" },
    },
    {
      name: "CMCreateBackup",
      path: "create",
      beforeEnter: courseMaintenanceBeforeEnter,
      component: () => import("../views/coursemaintenance/CreateBackup.vue"),
      meta: { breadcrumb: "Create backup" },
    },
    {
      name: "CMCopyCourse",
      path: "copy",
      beforeEnter: courseMaintenanceBeforeEnter,
      component: () => import("../views/coursemaintenance/CopyCourse.vue"),
      meta: { breadcrumb: "Copy course" },
    },
    {
      name: "CMCc13",
      path: "cc13",
      beforeEnter: courseMaintenanceBeforeEnter,
      component: () => import("../views/coursemaintenance/Cc13.vue"),
      meta: { breadcrumb: "IMS CC 1.3" },
    },
    {
      name: "CMHistory",
      path: "history",
      beforeEnter: courseMaintenanceBeforeEnter,
      component: () => import("../views/coursemaintenance/ResourceHistory.vue"),
      meta: { breadcrumb: "Version history" },
    },
    {
      name: "CMRecycle",
      path: "recycle",
      beforeEnter: courseMaintenanceBeforeEnter,
      component: () => import("../views/coursemaintenance/RecycleCourse.vue"),
      meta: { breadcrumb: "Recycle course" },
    },
    {
      name: "CMSessionCopy",
      path: "session-copy",
      beforeEnter: sessionCopyBeforeEnter,
      component: () => import("../views/coursemaintenance/SessionCopy.vue"),
      meta: { breadcrumb: "Copy from course in session to another session" },
    },
    {
      name: "CMDelete",
      path: "delete",
      beforeEnter: courseMaintenanceBeforeEnter,
      component: () => import("../views/coursemaintenance/DeleteCourse.vue"),
      meta: { breadcrumb: "Delete course" },
    },
  ],
}
