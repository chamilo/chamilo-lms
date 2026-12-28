<template>
  <div
    v-if="showLoginForm"
    :class="{ 'login-section--embedded': embedded }"
    class="login-section filled-fields"
  >
    <h2
      v-if="!embedded"
      class="login-section__title"
    >
      {{ t("Sign in") }}
    </h2>

    <form
      v-if="
        'ldap' === platformConfigStore.forcedLoginMethod ||
        ([null, 'platform'].includes(platformConfigStore.forcedLoginMethod) && platformConfigStore.localLoginOffered)
      "
      class="login-section__form"
      @submit.prevent="onSubmitLoginForm"
    >
      <BaseCheckbox
        v-if="platformConfigStore.ldapAuth?.enabled && 'ldap' !== platformConfigStore.forcedLoginMethod"
        id="chb-ldap"
        v-model="ldapAuth"
        :label="platformConfigStore.ldapAuth.title"
        name="ldap_auth"
      />

      <div class="field">
        <InputText
          id="login"
          v-model="login"
          :invalid="'credentials' === rejectedInput"
          :placeholder="t('Username')"
          type="text"
          variant="filled"
          @blur="updateCaptchaStatus(login)"
          @focus="setFocusedField('login')"
        />
      </div>

      <div class="field">
        <Password
          v-model="password"
          :feedback="false"
          :invalid="'credentials' === rejectedInput"
          :placeholder="t('Password')"
          input-id="password"
          toggle-mask
          variant="filled"
          @focus="setFocusedField('password')"
        />
      </div>
      <div
        v-if="useVirtualKeyboard && focusedField && !requires2FA"
        class="field"
      >
        <VirtualKeyboard @key-press="handleVirtualKeyboardKey" />
      </div>
      <div
        v-if="captcha.required && !requires2FA"
        class="field"
      >
        <div class="mb-3">
          <img
            v-if="captcha.imageUrl"
            :src="captcha.imageUrl"
            :alt="t('Login captcha')"
            class="block w-full max-w-[220px] rounded border border-gray-25 bg-white"
          />
        </div>
        <InputText
          v-model="captcha.code"
          :invalid="'captcha' === rejectedInput"
          :placeholder="t('Enter captcha code')"
          type="text"
          variant="filled"
          @input="rejectedInput = null"
        />
        <button
          class="mt-2 text-body-2 text-primary hover:underline"
          type="button"
          @click="refreshCaptcha"
        >
          {{ t("Refresh captcha") }}
        </button>
        <p
          v-if="captcha.blocked && captcha.blockedSeconds > 0"
          class="mt-2 text-body-2 text-danger"
        >
          {{ t("Captcha is temporarily blocked. Please try again later.") }}
        </p>
      </div>
      <div
        v-if="requires2FA"
        class="field"
      >
        <label for="login-authentication-code">{{ t("Authentication code or recovery code") }}</label>
        <InputText
          id="login-authentication-code"
          v-model="totp"
          :invalid="'totp' === rejectedInput"
          :placeholder="t('Authentication code or recovery code')"
          autocomplete="one-time-code"
          maxlength="19"
          name="totp"
          type="text"
          variant="filled"
        />
      </div>

      <div
        v-if="isHttps && rememberMeEnabled"
        class="field login-section__remember-me"
      >
        <ToggleSwitch
          id="remember_me"
          v-model="remember"
          input-id="remember_me"
          name="_remember_me"
          tabindex="4"
        />
        <label
          for="remember_me"
          v-text="t('Remember me')"
        />
      </div>

      <div class="field login-section__buttons">
        <Button
          :label="requires2FA ? t('Submit code') : t('Sign in')"
          :loading="isLoading"
          type="submit"
        />

        <a
          v-if="allowRegistration && !embedded"
          class="btn btn--primary-outline"
          href="/register"
          tabindex="3"
          v-text="t('Sign up')"
        />
      </div>

      <div class="field text-center">
        <a
          id="forgot"
          class="field"
          href="/lost-password"
          tabindex="5"
          v-text="t('Forgot your password?')"
        />
      </div>
    </form>

    <LoginOAuth2Buttons v-if="!embedded" />
    <div
      v-if="!embedded"
      class="mt-3"
    >
      <CategoryLinks category="menu_links" />
      <CategoryLinks category="menu_public_links" />
    </div>
  </div>
</template>

<script setup>
import { computed, onMounted, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import Button from "primevue/button"
import InputText from "primevue/inputtext"
import Password from "primevue/password"
import ToggleSwitch from "primevue/toggleswitch"
import BaseCheckbox from "./basecomponents/BaseCheckbox.vue"
import LoginOAuth2Buttons from "./login/LoginOAuth2Buttons.vue"
import CategoryLinks from "./page/CategoryLinks.vue"
import { useLogin } from "../composables/auth/login"
import { usePlatformConfig } from "../store/platformConfig"
import VirtualKeyboard from "./login/VirtualKeyboard.vue"

const useVirtualKeyboard = computed(() => {
  return "true" === platformConfigStore.getSetting("platform.use_virtual_keyboard")
})
const props = defineProps({
  // Shown inside the session-lost dialog: the user signs back in without leaving the current page.
  embedded: {
    type: Boolean,
    default: false,
  },
})

const isInIframe = !props.embedded && window.self !== window.top
const isHttps = window.location.protocol === "https:"
const showLoginForm = ref(!isInIframe)

if (isInIframe) {
  // The original iframe escape was added for same-origin learning-path content.
  // OAuth clients can host Chamilo in a cross-origin authorization frame, where
  // reading window.top.location is forbidden. In that case the current URL is
  // already /login?redirect=/oauth/authorize..., so preserve it verbatim and use
  // an absolute Chamilo URL when trying to escape the frame.
  let topTarget = window.location.href
  let hasSameOriginParent = false

  try {
    const parent = new URL(window.top.location.href)

    if (parent.origin === window.location.origin) {
      hasSameOriginParent = true
      const redirectPath = parent.pathname + parent.search + parent.hash
      topTarget = `${window.location.origin}/login?redirect=${encodeURIComponent(redirectPath)}`
    }
  } catch {
    // Cross-origin parent: keep the current absolute login URL, including its
    // OAuth redirect parameter, and leave the form visible as a fallback.
  }

  showLoginForm.value = !hasSameOriginParent

  try {
    window.top.location.href = topTarget
  } catch {
    // Sandboxed frames can reject top navigation. Never leave the user with an
    // empty Chamilo shell in that case; allow authentication inside the frame.
    showLoginForm.value = true
  }
}

const { t } = useI18n()
const platformConfigStore = usePlatformConfig()

const allowRegistration = computed(() => {
  return "false" !== platformConfigStore.getSetting("registration.allow_registration")
})

// No setting during a rolling upgrade means the previous 14-day behavior.
const rememberMeEnabled = computed(() => String(platformConfigStore.getSetting("security.remember_me_days")) !== "0")

const {
  redirectNotAuthenticated,
  submitLogin,
  isLoading,
  requires2FA,
  rejectedInput,
  captcha,
  refreshCaptcha,
  loadCaptchaStatus,
  updateCaptchaStatus,
} = useLogin({ inPlace: props.embedded })

const ldapAuth = ref(false)
const login = ref("")
const password = ref("")
const focusedField = ref(null)
const totp = ref("")
const remember = ref(false)

// The composable empties the captcha code after a failure, so that field clears its mark on input.
watch([login, password, totp], () => {
  rejectedInput.value = null
})

function setFocusedField(field) {
  focusedField.value = field
}

function handleVirtualKeyboardKey(key) {
  if (!focusedField.value) {
    return
  }

  const target = "password" === focusedField.value ? password : login

  if ("backspace" === key) {
    target.value = target.value.slice(0, -1)

    return
  }

  if ("space" === key) {
    target.value += " "

    return
  }

  if ("clear" === key) {
    target.value = ""

    return
  }

  target.value += key
}

/**
 * Submits the login form, delegating the login and captcha flow to the composable.
 * @returns {Promise<void>}
 */
async function onSubmitLoginForm() {
  await submitLogin({
    login: login.value,
    password: password.value,
    totp: requires2FA.value ? totp.value : null,
    _remember_me: isHttps && rememberMeEnabled.value ? remember.value : false,
    isLoginLdap: ldapAuth.value,
  })
}

onMounted(async () => {
  if (!props.embedded) {
    await redirectNotAuthenticated()
  }

  await loadCaptchaStatus(login.value)
})
</script>
