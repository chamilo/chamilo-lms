import { defineStore } from "pinia"
import platformConfigService from "../services/platformConfigService"
import { computed, ref } from "vue"

export const usePlatformConfig = defineStore("platformConfig", () => {
  const isLoading = ref(false)
  const settings = ref([])
  const studentView = ref("teacherview")
  const plugins = ref([])
  const visualTheme = ref("chamilo")
  // The authentication methods as the server sends them; the computed values below are what a login page offers
  const allOauth2Providers = ref([])
  const allLdapAuth = ref(null)
  const serverForcedLoginMethod = ref(null)
  // The method (an OAuth2 provider name, "ldap" or "platform") of each login route declared in authentication.yaml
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
  // "platform" is the local login form (username and password of a Chamilo account)
  const localLoginOffered = computed(() => isLoginMethodOffered("platform"))
  // On a login route, its method is the only one: the existing forced-method behaviour does the rest
  const forcedLoginMethod = computed(() => activeLoginMethod.value ?? serverForcedLoginMethod.value)

  function setActiveLoginRoute(route) {
    activeLoginRoute.value = route || null
  }

  async function findSettingsRequest() {
    isLoading.value = true

    try {
      const data = await platformConfigService.list()

      visualTheme.value = data.visual_theme

      settings.value = data.settings

      studentView.value = data.studentview

      plugins.value = data.plugins

      allOauth2Providers.value = data.oauth2_providers

      allLdapAuth.value = data.ldap_auth

      serverForcedLoginMethod.value = data.forced_login_method

      loginRoutes.value = data.login_routes || {}
    } catch (e) {
      console.log(e)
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
    oauth2Providers,
    ldapAuth,
    localLoginOffered,
    forcedLoginMethod,
    loginRoutes,
    setActiveLoginRoute,
    setStudentViewEnabled,
  }
})
