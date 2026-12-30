import { defineStore } from "pinia"
import platformConfigService from "../services/platformConfigService"
import { computed, ref } from "vue"

export const usePlatformConfig = defineStore("platformConfig", () => {
  const isLoading = ref(false)
  const settings = ref([])
  const studentView = ref("teacherview")
  const plugins = ref([])
  const visualTheme = ref("chamilo")
  // The image at the bottom of the pages of each slot, null when the administrator removed it
  const pageBackgrounds = ref({})
  // The authentication methods as the server sends them; the computed values below are what a login page offers
  const allOauth2Providers = ref([])
  const allLdapAuth = ref(null)
  const allCasAuth = ref(null)
  const serverForcedLoginMethod = ref(null)
  // The method (an OAuth2 provider name, "cas", "ldap" or "platform") of each login route declared in authentication.yaml
  const loginRoutes = ref({})
  // The login route of the current page, set by the router; null on every other page
  const activeLoginRoute = ref(null)

  const activeLoginMethod = computed(() => loginRoutes.value[activeLoginRoute.value] ?? null)

  // A method with a login route is offered on that route only; its route offers nothing else
  function isLoginMethodOffered(method) {
    if (activeLoginMethod.value) {
      return method === activeLoginMethod.value
    }

    return !Object.values(loginRoutes.value).includes(method)
  }

  const oauth2Providers = computed(() =>
    (allOauth2Providers.value || []).filter((provider) => isLoginMethodOffered(provider.name)),
  )
  const ldapAuth = computed(() => (isLoginMethodOffered("ldap") ? allLdapAuth.value : null))
  const casAuth = computed(() => (isLoginMethodOffered("cas") ? allCasAuth.value : null))
  // "platform" is the local login form (username and password of a Chamilo account)
  const localLoginOffered = computed(() => isLoginMethodOffered("platform"))
  // On a login route, its method is the only one: the existing forced-method behaviour does the rest
  const forcedLoginMethod = computed(() => activeLoginMethod.value ?? serverForcedLoginMethod.value)

  function setActiveLoginRoute(route) {
    activeLoginRoute.value = route || null
  }
  // Logout link with the CSRF token the logout firewall requires
  const logoutUrl = ref("/logout")

  function isValidConfiguration(data) {
    return (
      data &&
      "object" === typeof data.settings &&
      !Array.isArray(data.settings) &&
      Object.keys(data.settings).length > 0
    )
  }

  async function loadConfiguration() {
    try {
      const data = await platformConfigService.list()
      if (isValidConfiguration(data)) {
        return data
      }

      console.warn("[PlatformConfig] Invalid configuration response; retrying with fetch")
    } catch (error) {
      // An explicit authentication denial must not be hidden by a second request.
      if (401 === error?.response?.status || 403 === error?.response?.status) {
        throw error
      }

      console.warn("[PlatformConfig] Unable to load configuration via Axios; retrying with fetch", error)
    }

    // Recover from an interrupted or malformed Axios response without affecting
    // other services. This endpoint is read-only and already returns plain JSON.
    const response = await fetch("/platform-config/list", {
      credentials: "same-origin",
      cache: "no-store",
      headers: { Accept: "application/json" },
    })

    if (!response.ok) {
      throw new Error(`[PlatformConfig] Configuration request failed: HTTP ${response.status}`)
    }

    const data = await response.json()
    if (!isValidConfiguration(data)) {
      throw new Error("[PlatformConfig] Invalid configuration response")
    }

    return data
  }

  async function findSettingsRequest() {
    isLoading.value = true

    try {
      const data = await loadConfiguration()

      visualTheme.value = data.visual_theme
      pageBackgrounds.value = data.page_backgrounds || {}
      settings.value = data.settings
      studentView.value = data.studentview
      plugins.value = data.plugins
      allOauth2Providers.value = data.oauth2_providers
      allLdapAuth.value = data.ldap_auth
      allCasAuth.value = data.cas_auth ?? null
      serverForcedLoginMethod.value = data.forced_login_method
      loginRoutes.value = data.login_routes || {}
      logoutUrl.value = data.logout_url || "/logout"
    } catch (error) {
      // Keep the last successfully loaded configuration after a transient error.
      console.error("[PlatformConfig] Unable to initialize platform settings", error)
    } finally {
      isLoading.value = false
    }
  }

  async function initialize() {
    await findSettingsRequest()
  }

  const getSetting = computed(
    () => (variable) => (settings.value && settings.value[variable] ? settings.value[variable] : null),
  )

  const isStudentViewActive = computed(() => "studentview" === studentView.value)

  function setStudentViewEnabled(enabled) {
    studentView.value = enabled ? "studentview" : "teacherview"
  }

  return {
    isLoading,
    settings,
    studentView,
    plugins,
    initialize,
    getSetting,
    isStudentViewActive,
    visualTheme,
    pageBackgrounds,
    oauth2Providers,
    ldapAuth,
    casAuth,
    localLoginOffered,
    forcedLoginMethod,
    logoutUrl,
    loginRoutes,
    setActiveLoginRoute,
    setStudentViewEnabled,
  }
})
