import { defineStore } from "pinia"
import platformConfigService from "../services/platformConfigService"
import { ref } from "vue"
import { courseContextKey } from "../utils/lpExerciseEmbedding"

export const useCourseSettings = defineStore("courseSettings", () => {
  const isLoading = ref(false)
  const settings = ref({})
  const settingsByCategory = ref({})
  let loadedContextKey = ""

  async function loadCourseSettings(courseId, sessionId = null) {
    isLoading.value = true
    loadedContextKey = ""

    try {
      const params = { cid: courseId }
      if (sessionId) {
        params.sid = sessionId
      }

      const data = await platformConfigService.listCourseSettings(params)

      settings.value = data.settings || {}
      settingsByCategory.value = data.settings_by_category || {}
      loadedContextKey = courseContextKey(courseId, sessionId)
    } catch (e) {
      console.error("Error loading course settings:", e)
      settings.value = {}
      settingsByCategory.value = {}
    } finally {
      isLoading.value = false
    }
  }

  function resetCourseSettings() {
    loadedContextKey = ""
    settings.value = {}
    settingsByCategory.value = {}
  }

  function getLoadedLpExerciseSettings(cid, sid) {
    if (isLoading.value || loadedContextKey !== courseContextKey(cid, sid) || !Object.keys(settings.value).length) {
      return null
    }

    return { settings: settings.value, settingsByCategory: settingsByCategory.value }
  }

  function restoreLpExerciseSettings(snapshot, cid, sid) {
    if (
      !snapshot?.settings ||
      typeof snapshot.settings !== "object" ||
      Array.isArray(snapshot.settings) ||
      !Object.keys(snapshot.settings).length ||
      !snapshot.settingsByCategory ||
      typeof snapshot.settingsByCategory !== "object" ||
      Array.isArray(snapshot.settingsByCategory)
    ) {
      return false
    }

    settings.value = snapshot.settings
    settingsByCategory.value = snapshot.settingsByCategory
    loadedContextKey = courseContextKey(cid, sid)
    return true
  }

  function setSetting(variable, value, category = null) {
    if (!variable) {
      return
    }

    settings.value = { ...settings.value, [variable]: value }

    if (category) {
      const categorySettings = { ...(settingsByCategory.value[category] || {}), [variable]: value }
      settingsByCategory.value = { ...settingsByCategory.value, [category]: categorySettings }
    }
  }

  function hasOwn(object, key) {
    return Object.prototype.hasOwnProperty.call(object || {}, key)
  }

  function getSetting(variable, category = null) {
    if (!variable) {
      return null
    }

    if (category) {
      const categorySettings = settingsByCategory.value?.[category] || {}

      if (hasOwn(categorySettings, variable)) {
        return categorySettings[variable]
      }
    }

    // Backward-compatible fallback.
    // Keep the original flat behavior for all existing callers.
    return settings.value[variable] || null
  }

  function isSettingEnabled(variable, category = null) {
    const value = getSetting(variable, category)

    if (value === true || value === 1) {
      return true
    }

    const normalized = String(value ?? "")
      .trim()
      .toLowerCase()

    return normalized === "true" || normalized === "1"
  }

  return {
    isLoading,
    settings,
    settingsByCategory,
    loadCourseSettings,
    resetCourseSettings,
    getLoadedLpExerciseSettings,
    restoreLpExerciseSettings,
    setSetting,
    getSetting,
    isSettingEnabled,
  }
})
