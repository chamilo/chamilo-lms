<template>
  <div class="mx-auto w-full max-w-3xl p-4">
    <div
      v-if="isLoading"
      class="p-4 text-center"
    >
      {{ t("Loading") }}
    </div>

    <BaseMessage
      v-else-if="loadError"
      type="danger"
    >
      {{ loadError }}
    </BaseMessage>

    <div v-else-if="successMessage">
      <h1 class="mb-4 text-2xl font-semibold">{{ data.labels.title }}</h1>
      <BaseMessage
        class="mb-4"
        type="success"
      >
        {{ successMessage }}
      </BaseMessage>
      <BaseButton
        :label="t('Sign in')"
        icon="account-key"
        :route="{ name: 'Login' }"
        type="primary"
      />
    </div>

    <form
      v-else-if="data"
      novalidate
      @submit.prevent="onSubmit"
    >
      <h1 class="mb-4 text-2xl font-semibold">{{ data.labels.title }}</h1>

      <BaseMessage
        v-if="generalError"
        class="mb-4"
        type="danger"
      >
        {{ generalError }}
      </BaseMessage>

      <div class="flex flex-col gap-4">
        <BaseInputText
          form-submitted
          id="user"
          v-model="form.user"
          :error-text="errors.user"
          :help-text="data.labels.identifierHelp"
          :is-invalid="!!errors.user"
          :label="data.labels.identifier"
          name="user"
          required
          show-required-marker
        />

        <div v-if="data.captcha">
          <img
            :src="captchaUrl"
            :aria-label="data.labels.captchaHelp"
            alt=""
            class="mb-2 block w-full max-w-[220px] cursor-pointer rounded-lg border border-gray-25 bg-white"
            role="button"
            tabindex="0"
            @click="refreshCaptcha"
            @keydown.enter.prevent="refreshCaptcha"
            @keydown.space.prevent="refreshCaptcha"
          />
          <BaseInputText
            form-submitted
            id="captcha"
            v-model="form.captcha"
            :error-text="errors.captcha"
            :help-text="data.labels.captchaHelp"
            :is-invalid="!!errors.captcha"
            :label="data.labels.captcha"
            name="captcha"
            required
            show-required-marker
          />
          <BaseButton
            :label="t('Refresh captcha')"
            icon="refresh"
            only-icon
            size="small"
            type="primary-text"
            @click="refreshCaptcha"
          />
        </div>

        <div>
          <BaseButton
            :disabled="isSubmitting"
            :is-loading="isSubmitting"
            :label="data.labels.submit"
            icon="send"
            is-submit
            type="success"
          />
        </div>
      </div>
    </form>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from "vue"
import { useI18n } from "vue-i18n"
import baseService from "../../services/baseService"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"

const { t } = useI18n()
const isLoading = ref(true)
const isSubmitting = ref(false)
const data = ref(null)
const loadError = ref("")
const generalError = ref("")
const successMessage = ref("")
const captchaStamp = ref(Date.now())

const form = reactive({
  user: "",
  captcha: "",
})
const errors = reactive({})

const captchaUrl = computed(() => `/login/captcha/image?ts=${captchaStamp.value}`)

function clearErrors() {
  Object.keys(errors).forEach((key) => delete errors[key])
  generalError.value = ""
}

function refreshCaptcha() {
  captchaStamp.value = Date.now()
  form.captcha = ""
}

async function load() {
  try {
    const response = await baseService.get("/lost-password-data", {}, { skipCourseContext: true })

    if (response.redirectUrl) {
      window.location.assign(response.redirectUrl)

      return
    }

    data.value = response
  } catch (error) {
    loadError.value = error?.response?.data?.error || t("Error")
  } finally {
    isLoading.value = false
  }
}

async function onSubmit() {
  if (isSubmitting.value) {
    return
  }

  clearErrors()
  isSubmitting.value = true

  const payload = new FormData()
  payload.set("user", form.user)
  if (data.value.captcha) {
    payload.set("captcha", form.captcha)
  }

  try {
    const response = await baseService.post("/lost-password-submit", payload, {}, { skipCourseContext: true })

    if (response.redirectUrl) {
      window.location.assign(response.redirectUrl)

      return
    }

    successMessage.value = response.message
    form.user = ""
    form.captcha = ""
    window.scrollTo({ top: 0 })
  } catch (error) {
    const body = error?.response?.data
    if (body?.fieldErrors && "object" === typeof body.fieldErrors) {
      Object.assign(errors, body.fieldErrors)
    }
    generalError.value = body?.error || t("Error")
    if (data.value.captcha) {
      refreshCaptcha()
    }
    window.scrollTo({ top: 0 })
  } finally {
    isSubmitting.value = false
  }
}

onMounted(load)
</script>
