import { computed } from "vue"
import { useRoute } from "vue-router"
import { storeToRefs } from "pinia"
import { usePlatformConfig } from "../store/platformConfig"
import { useSecurityStore } from "../store/securityStore"
import { resolveHelpUrl } from "../utils/helpLink"

function normalizeBooleanFlag(value) {
  if (typeof value === "boolean") {
    return value
  }

  if (typeof value === "string") {
    return value === "true"
  }

  return false
}

/**
 * Help link of the top bar, driven by the "enable_help_link" display setting.
 */
export function useHelpLink() {
  const route = useRoute()
  const platformConfigStore = usePlatformConfig()
  const securityStore = useSecurityStore()
  const { isAdmin, isTeacher, isCurrentTeacher } = storeToRefs(securityStore)

  const showHelpLink = computed(() => normalizeBooleanFlag(platformConfigStore.getSetting("display.enable_help_link")))

  const helpUrl = computed(() => {
    // Legacy pages are not Vue routes, so read the browser location and use the route only to react to changes.
    const path = route?.fullPath ? window.location.pathname : ""

    return resolveHelpUrl(path, {
      isAdmin: isAdmin.value,
      isTeacher: isTeacher.value,
      isCourseTeacher: isCurrentTeacher.value,
    })
  })

  return {
    showHelpLink,
    helpUrl,
  }
}
