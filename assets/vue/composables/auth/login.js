import { computed, reactive, ref } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useSecurityStore } from "../../store/securityStore"
import { usePlatformConfig } from "../../store/platformConfig"
import securityService from "../../services/securityService"
import { useNotification } from "../notification"
import { resetSessionNotice } from "../sessionNotice"
import i18n, { setLocale } from "../../i18n"

function isValidHttpUrl(string) {
  try {
    const url = new URL(string)
    return url.protocol === "http:" || url.protocol === "https:"
  } catch {
    return false
  }
}

// Extract a usable language code from backend response
function pickUserLang(data) {
  // Try common fields first, then nested user fields
  return (
    data?.language ||
    data?.locale ||
    data?.lang ||
    data?.user?.language ||
    data?.user?.locale ||
    data?.user?.lang ||
    null
  )
}

// Apply language immediately (no page reload)
function applyUserLocale(data) {
  const lang = pickUserLang(data)
  if (lang) {
    const next = String(lang)
    if (i18n.global.locale.value !== next) {
      setLocale(next)
    }
  }
}

// Normalize and sanitize redirect URL so that:
// - It always returns a root-relative URL ("/path?query#hash") or null if invalid
// - Strips any origin from absolute URLs (prevents open redirects)
// - Handles protocol-relative paths ("//evil.com/path" → "/path")
function normalizeRedirectUrl(rawRedirect) {
  if (!rawRedirect) {
    return null
  }

  try {
    // Root-relative path: parse with a dummy base to normalize "//" prefix attacks
    if (rawRedirect.startsWith("/")) {
      const url = new URL(rawRedirect, "https://x")

      return url.pathname + url.search + url.hash
    }

    // Absolute URL: validate protocol, then strip origin (prevents open redirects)
    if (!isValidHttpUrl(rawRedirect)) {
      return null
    }

    const url = new URL(rawRedirect)

    return url.pathname + url.search + url.hash
  } catch (e) {
    console.warn("[login] Invalid redirect param:", rawRedirect, e)
    return null
  }
}

function hardRedirect(target) {
  const [withoutHash, hash = ""] = target.split("#")
  const [path, rawQuery = ""] = withoutHash.split("?")
  const sp = new URLSearchParams(rawQuery)

  // Cache buster only for legacy PHP pages
  if (path.endsWith(".php")) {
    sp.set("_", Date.now().toString())
  }

  const qs = sp.toString()

  window.location.replace(path + (qs ? `?${qs}` : "") + (hash ? `#${hash}` : ""))
}

/**
 * @param {Object} [options]
 * @param {boolean} [options.inPlace=false] Re-authenticate without leaving the current page (used by the
 *   session-lost dialog): the route's redirect parameter and the login destination are ignored. When the same
 *   user signs back in, the page just goes on; when somebody else does, the whole app is reloaded so nothing
 *   loaded for the previous user stays on screen.
 */
export function useLogin({ inPlace = false } = {}) {
  const route = useRoute()
  const router = useRouter()
  const securityStore = useSecurityStore()
  const platformConfigurationStore = usePlatformConfig()
  const { showErrorNotification } = useNotification()

  const isLoading = ref(false)
  const requires2FA = ref(false)
  // What the server refused with a 401: "credentials", "captcha", "totp" or null.
  const rejectedInput = ref(null)

  const captcha = reactive({
    required: false,
    code: "",
    imageUrl: "",
    blocked: false,
    blockedSeconds: 0,
  })

  const captchaAllowed = computed(() => "true" === platformConfigurationStore.getSetting("security.allow_captcha"))

  async function performLogin({
    login,
    password,
    _remember_me,
    totp = null,
    captcha_code = null,
    isLoginLdap = false,
  }) {
    isLoading.value = true
    rejectedInput.value = null
    if (!totp) {
      requires2FA.value = false
    }

    // Who the page was loaded for, to tell a re-login from a switch of account.
    const previousUserId = securityStore.user?.id ?? securityStore.lastAuthenticatedUserId ?? null

    try {
      // Prepare payload as expected by securityService
      const payload = {
        login,
        password,
        _remember_me,
        totp,
        captcha_code,
      }

      // Add returnUrl if exists in query param, but sanitize it first
      const rawReturnUrl = inPlace ? null : route.query.redirect?.toString() || null
      const safeReturnUrl = rawReturnUrl ? normalizeRedirectUrl(rawReturnUrl) : null
      if (safeReturnUrl) {
        payload.returnUrl = safeReturnUrl
      }

      const responseData =
        isLoginLdap || "ldap" === platformConfigurationStore.forcedLoginMethod
          ? await securityService.loginLdap(payload)
          : await securityService.login(payload)

      // Handle 2FA flow
      if (responseData.requires2FA && !payload.totp) {
        requires2FA.value = true
        return { success: false, requires2FA: true }
      }

      // If backend forces password rotation, still apply locale before redirect
      if (responseData.rotate_password && responseData.redirect) {
        applyUserLocale(responseData)
        const safeRedirect = normalizeRedirectUrl(responseData.redirect.toString())
        window.location.href = safeRedirect || "/"
        return { success: true, rotate: true }
      }

      // Backend explicit error
      if (responseData.error) {
        showErrorNotification(responseData.error)

        return {
          success: false,
          error: responseData.error,
          captchaRequired: !!responseData.captchaRequired,
          captchaBlocked: !!responseData.captchaBlocked,
          captchaBlockedSeconds: responseData.captchaBlockedSeconds || 0,
        }
      }

      // Terms and conditions redirect (apply locale before navigating)
      if (responseData.load_terms && responseData.redirect) {
        applyUserLocale(responseData)
        const safeRedirect = normalizeRedirectUrl(responseData.redirect.toString())
        const target = safeRedirect || "/"
        window.location.href = target
        return { success: true, redirect: target }
      }

      if (responseData.requires2FAEnrolment && responseData.redirect) {
        applyUserLocale(responseData)
        window.location.href = normalizeRedirectUrl(responseData.redirect.toString()) || "/"
        return { success: true }
      }

      // External redirect param (apply locale before navigating)
      if (!inPlace && route.query.redirect) {
        applyUserLocale(responseData)

        const rawRedirect = route.query.redirect.toString()
        const safeRedirect = normalizeRedirectUrl(rawRedirect)

        if (safeRedirect) {
          // Full reload here is intentional so the full app shell is rebuilt.
          window.location.href = safeRedirect
          return { success: true }
        }
      }

      // Fallback backend redirect (apply locale before navigating)
      if (responseData.redirect) {
        applyUserLocale(responseData)
        const safeRedirect = normalizeRedirectUrl(responseData.redirect.toString())
        window.location.href = safeRedirect || "/"
        return { success: true }
      }

      // Save user info; the login destination is not part of it
      const { afterLogin, ...userData } = responseData

      if (inPlace && (null === previousUserId || String(userData.id) !== String(previousUserId))) {
        // Another account signed in on a page loaded for someone else: do not keep that page's data
        // (stores, forms, caches) around, rebuild the whole app from the server's point of view.
        window.location.replace("/")

        return { success: true, userChanged: true }
      }

      securityStore.setUser(userData)
      resetSessionNotice()
      securityStore.clearSessionLost()

      // Apply locale NOW so the UI switches before we route
      applyUserLocale(responseData)

      await platformConfigurationStore.initialize()

      if (inPlace) {
        return { success: true, userChanged: false }
      }

      // Redirect again if redirect param still exists (after login)
      if (route.query.redirect) {
        const rawRedirectAfter = route.query.redirect.toString()
        const safeRedirectAfter = normalizeRedirectUrl(rawRedirectAfter)

        if (safeRedirectAfter) {
          await router.replace(safeRedirectAfter)
          return { success: true }
        }
      }

      // Destination computed by the server from the login redirect settings
      const target = normalizeRedirectUrl(afterLogin?.toString()) || "/"

      const isLegacyTarget = target.includes(".php") || target.startsWith("/main/")
      if (isLegacyTarget) {
        hardRedirect(target)
        return { success: true, redirect: target }
      }

      await router.replace(target)

      return { success: true }
    } catch (error) {
      const errorMessage = error.response?.data?.error || "An error occurred during login."
      showErrorNotification(errorMessage)

      if (401 === error.response?.status) {
        if (error.response.data?.captchaRequired) {
          rejectedInput.value = "captcha"
        } else {
          rejectedInput.value = totp ? "totp" : "credentials"
        }
      }

      return {
        success: false,
        error: errorMessage,
        captchaRequired: !!error.response?.data?.captchaRequired,
        captchaBlocked: !!error.response?.data?.captchaBlocked,
        captchaBlockedSeconds: error.response?.data?.captchaBlockedSeconds || 0,
      }
    } finally {
      isLoading.value = false
    }
  }

  /**
   * Resets the transient captcha state (typed code and block info).
   * @returns {void}
   */
  function resetCaptchaState() {
    captcha.code = ""
    captcha.blocked = false
    captcha.blockedSeconds = 0
  }

  /**
   * Refreshes the captcha image URL with a cache-busting timestamp.
   * @returns {Promise<void>}
   */
  async function refreshCaptcha() {
    captcha.imageUrl = `/login/captcha/image?ts=${Date.now()}`
  }

  /**
   * Loads the captcha status for the given username from the backend.
   * Skips the request entirely when captcha is not allowed by the platform.
   * @param {string} [username=""]
   * @returns {Promise<void>}
   */
  async function loadCaptchaStatus(username = "") {
    if (!captchaAllowed.value) {
      return
    }

    try {
      const response = await securityService.getLoginCaptchaStatus(username || "")

      captcha.required = !!response.enabled
      captcha.blocked = !!response.blocked
      captcha.blockedSeconds = response.remainingSeconds || 0
      captcha.imageUrl = response.imageUrl || ""

      if (!captcha.required) {
        resetCaptchaState()
        captcha.imageUrl = ""
      }
    } catch {
      captcha.required = false
      captcha.blocked = false
      captcha.blockedSeconds = 0
      captcha.imageUrl = ""
    }
  }

  /**
   * Loads the captcha status on demand (e.g. when the username field loses
   * focus), unless the 2FA step is currently active.
   * @param {string} [username=""]
   * @returns {Promise<void>}
   */
  async function updateCaptchaStatus(username = "") {
    if (requires2FA.value) {
      return
    }

    await loadCaptchaStatus(username)
  }

  /**
   * Orchestrates a login submission together with the captcha flow: ensures a
   * captcha image is shown when required, performs the login, and refreshes the
   * captcha state from the result on block or failure.
   * @param {Object} credentials
   * @param {string} credentials.login
   * @param {string} credentials.password
   * @param {string|null} [credentials.totp=null]
   * @param {boolean} [credentials._remember_me=false]
   * @param {boolean} [credentials.isLoginLdap=false]
   * @returns {Promise<Object>}
   */
  async function submitLogin({ login, password, totp = null, _remember_me = false, isLoginLdap = false }) {
    if (!requires2FA.value && captcha.required && !captcha.imageUrl) {
      await refreshCaptcha()
    }

    const result = await performLogin({
      login,
      password,
      totp,
      captcha_code: captcha.required ? captcha.code : null,
      _remember_me,
      isLoginLdap,
    })

    if (result?.captchaBlocked) {
      captcha.blocked = true
      captcha.blockedSeconds = result.captchaBlockedSeconds || 0
      captcha.code = ""
      await refreshCaptcha()

      return result
    }

    if (result?.captchaRequired || (!result?.success && !requires2FA.value)) {
      captcha.code = ""
      await loadCaptchaStatus(login)

      if (captcha.required && !captcha.imageUrl) {
        await refreshCaptcha()
      }
    }

    return result
  }

  async function redirectNotAuthenticated() {
    if (!securityStore.isAuthenticated) {
      return
    }

    const rawRedirect = route.query.redirect?.toString()
    const safeRedirect = rawRedirect ? normalizeRedirectUrl(rawRedirect) : null

    if (safeRedirect) {
      // The login redirect can target a server-side Symfony route (notably
      // /oauth/authorize) or a legacy PHP page. Force a real HTTP navigation so
      // Vue Router cannot swallow the redirect as an unmatched SPA route.
      window.location.assign(safeRedirect)

      return
    }

    await router.replace({ name: "Home" })
  }

  return {
    isLoading,
    requires2FA,
    rejectedInput,
    performLogin,
    submitLogin,
    redirectNotAuthenticated,
    captcha,
    refreshCaptcha,
    loadCaptchaStatus,
    updateCaptchaStatus,
  }
}
