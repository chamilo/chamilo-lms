import { defineStore } from "pinia"
import courseService from "../services/courseService"
import { ref } from "vue"
import sessionService from "../services/sessionService"
import { useCourseSettings } from "./courseSettingStore"
import { courseContextKey, sameUserRoles } from "../utils/lpExerciseEmbedding"
import { useSecurityStore } from "./securityStore"

export const useCidReqStore = defineStore("cidReq", () => {
  /**
   * @type {Ref<{id: number, "@id": string} | null>}
   */
  const course = ref(null)
  /**
   * @type {Ref<{id: number, "@id": string} | null>}
   */
  const session = ref(null)
  /**
   * @type {Ref<{id: number, "@id": string} | null>}
   */
  const group = ref(null)
  const isCourseLoaded = ref(true)
  let loadedCourseContextKey = ""
  let loadedCourseUser = null
  let loadedSessionUser = null

  const courseSettingsStore = useCourseSettings()
  const securityStore = useSecurityStore()

  /**
   * Returns the current user's id and personal roles. The contextual ROLE_CURRENT_COURSE_* roles are left out:
   * the router publishes them only after the course has loaded, so they would never match the identity recorded then.
   * @returns {{id: number, roles: string[]}|null}
   */
  function getCurrentUserIdentity() {
    const user = securityStore.user
    return user?.id && Array.isArray(user.roles)
      ? { id: user.id, roles: user.roles.filter((role) => !role.startsWith("ROLE_CURRENT_COURSE_")) }
      : null
  }

  const resetCid = () => {
    loadedCourseContextKey = ""
    loadedCourseUser = null
    loadedSessionUser = null
    course.value = null
    session.value = null
    group.value = null

    courseSettingsStore.resetCourseSettings()
  }

  const setCourseByIri = async (cId, sid = 0, force = false, sessionLoaded = null) => {
    const courseIri = `/api/courses/${cId}`

    if (!force && course.value && courseIri === course.value["@id"]) {
      return
    }

    isCourseLoaded.value = false
    loadedCourseContextKey = ""
    loadedCourseUser = null
    const loadingUser = getCurrentUserIdentity()

    const coursePromise = courseService.find(courseIri, { sid })
    const courseSettingsPromise = courseSettingsStore.loadCourseSettings(cId, sid)

    try {
      // Publish the course only once its session is in the store too: a component watching the course would
      // otherwise read it without its session and query the base course, which a session-only learner may not reach.
      const [loadedCourse] = await Promise.all([coursePromise, courseSettingsPromise, sessionLoaded])
      course.value = loadedCourse
      loadedCourseContextKey = courseContextKey(cId, sid)
      if (sameUserRoles(loadingUser, getCurrentUserIdentity())) {
        loadedCourseUser = loadingUser
      }
    } catch (error) {
      console.error(error)
    } finally {
      isCourseLoaded.value = true
    }
  }

  const refreshCourseById = (cId, sid = 0) => setCourseByIri(cId, sid, true)

  const setSessionByIri = async (sId, useBasic = true) => {
    const sessionIri = `/api/sessions/${sId}`

    if (session.value && sessionIri === session.value["@id"]) {
      return
    }

    loadedSessionUser = null
    const loadingUser = getCurrentUserIdentity()
    try {
      session.value = await sessionService.find(sessionIri, useBasic)
      if (sameUserRoles(loadingUser, getCurrentUserIdentity())) {
        loadedSessionUser = loadingUser
      }
    } catch (error) {
      console.error(error)
    }
  }

  const setCourseAndSessionById = (cId, sId = undefined, useBasic = true) => {
    if (!cId) {
      return Promise.resolve()
    }

    if (!sId) {
      return setCourseByIri(cId, sId)
    }

    const sessionPromise = setSessionByIri(sId, useBasic)
    const coursePromise = setCourseByIri(cId, sId, false, sessionPromise)

    return Promise.all([coursePromise, sessionPromise])
  }

  function getLoadedLpExerciseContext(cid, sid) {
    const key = courseContextKey(cid, sid)
    const courseSettings = courseSettingsStore.getLoadedLpExerciseSettings(cid, sid)
    if (
      !isCourseLoaded.value ||
      loadedCourseContextKey !== key ||
      !sameUserRoles(loadedCourseUser, getCurrentUserIdentity()) ||
      Number(course.value?.id) !== Number(cid) ||
      course.value?.["@id"] !== `/api/courses/${cid}` ||
      (sid > 0 && (
        Number(session.value?.id) !== Number(sid) ||
        session.value?.["@id"] !== `/api/sessions/${sid}` ||
        !sameUserRoles(loadedSessionUser, getCurrentUserIdentity())
      )) ||
      !courseSettings
    ) {
      return null
    }

    return { key, course: course.value, session: sid > 0 ? session.value : null, courseSettings }
  }

  function restoreLpExerciseContext(snapshot, cid, sid) {
    const key = courseContextKey(cid, sid)
    if (
      !isCourseLoaded.value ||
      course.value ||
      snapshot?.key !== key ||
      Number(snapshot.course?.id) !== Number(cid) ||
      snapshot.course?.["@id"] !== `/api/courses/${cid}` ||
      (sid > 0 && (
        Number(snapshot.session?.id) !== Number(sid) ||
        snapshot.session?.["@id"] !== `/api/sessions/${sid}`
      )) ||
      !courseSettingsStore.restoreLpExerciseSettings(snapshot.courseSettings, cid, sid)
    ) {
      return false
    }

    course.value = snapshot.course
    session.value = sid > 0 ? snapshot.session : null
    loadedCourseContextKey = key
    loadedCourseUser = getCurrentUserIdentity()
    loadedSessionUser = sid > 0 ? getCurrentUserIdentity() : null
    return true
  }

  return {
    course,
    session,
    group,

    resetCid,
    setCourseAndSessionById,
    refreshCourseById,
    getLoadedLpExerciseContext,
    restoreLpExerciseContext,

    isCourseLoaded,
  }
})
