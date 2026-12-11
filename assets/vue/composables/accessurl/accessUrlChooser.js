import { findUserActivePortals } from "../../services/accessurlService"
import { useSecurityStore } from "../../store/securityStore"
import { computed, ref } from "vue"
import { useNotification } from "../notification"
import securityService from "../../services/securityService"

export function useAccessUrlChooser() {
  const securityStore = useSecurityStore()

  const { showErrorNotification } = useNotification()

  const loadComponent = computed(() => !!(securityStore.isAuthenticated && window.is_login_url))
  const isLoading = ref(true)
  const accessUrls = ref([])

  async function init() {
    if (!loadComponent.value) {
      return
    }

    try {
      const items = await findUserActivePortals(securityStore.user["@id"])

      accessUrls.value = items

      if (1 === items.length) {
        isLoading.value = false

        if (!securityStore.isAdmin) {
          await doRedirectToPortal(items[0].url)
        }
      }
    } catch (error) {
      showErrorNotification(error)
    } finally {
      if (1 !== accessUrls.value.length) {
        isLoading.value = false
      }
    }
  }

  async function doRedirectToPortal(url) {
    try {
      const afterLogin = await securityService.loginTokenCheck(url, await securityService.loginTokenRequest())

      // The portal resolves its own after-login page (per profile, or the only course): land there, as when
      // logging in on that portal directly. Only a local path is accepted.
      if (
        "string" === typeof afterLogin &&
        afterLogin.startsWith("/") &&
        !afterLogin.startsWith("//") &&
        !afterLogin.includes("\\")
      ) {
        window.location.href = url.replace(/\/+$/, "") + afterLogin

        return
      }

      window.location.href = url
    } catch (error) {
      showErrorNotification(error)
    }
  }

  init().then(() => {})

  return {
    loadComponent,
    isLoading,
    accessUrls,
    doRedirectToPortal,
  }
}
