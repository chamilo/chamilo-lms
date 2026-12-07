<template>
  <div
    class="mx-auto w-full max-w-3xl p-4"
    :class="{ 'registration--embedded': data?.hideHeaders }"
  >
    <div
      v-if="isLoading"
      class="text-center text-gray-50"
    >
      {{ t("Loading") }}
    </div>

    <!-- Registration closed -->
    <div
      v-else-if="data?.closed"
      class="rounded-lg border border-gray-25 bg-white p-6 text-center"
    >
      <h1 class="mb-4 text-2xl font-semibold">{{ t("Registration") }}</h1>
      <p class="mb-4">{{ data.message }}</p>
      <BaseButton
        :label="t('Sign in')"
        icon="account-key"
        type="primary"
        :route="{ name: 'Login' }"
      />
    </div>

    <!-- Registered: confirmation of the "after registration" screen -->
    <RegisterAfter
      v-else-if="outcome"
      :outcome="outcome"
    />

    <!-- The form data could not be loaded: say so instead of leaving a blank page -->
    <div
      v-else-if="!data"
      class="rounded-lg bg-red-100 p-4 text-red-700"
      role="alert"
    >
      {{ generalError || t("Error") }}
    </div>

    <form
      v-else-if="data"
      class="rounded-lg border border-gray-25 bg-white p-6"
      novalidate
      @submit.prevent="onSubmit"
    >
      <h1 class="mb-4 text-2xl font-semibold">{{ t("Registration") }}</h1>

      <!-- eslint-disable-next-line vue/no-v-html -- administrator-authored page, purified when saved -->
      <div
        v-if="data.introHtml"
        class="mb-6"
        v-html="data.introHtml"
      />

      <div
        v-if="data.canCreateIntroPage"
        class="mb-4"
      >
        <BaseButton
          :label="t('Setting the registration page')"
          icon="plus"
          type="success"
          @click="createIntroPage"
        />
      </div>

      <div
        v-if="data.approvalNotice"
        class="mb-4 rounded-lg bg-blue-100 p-3 text-blue-700"
      >
        {{ data.approvalNotice }}
      </div>

      <div
        v-if="generalError"
        class="mb-4 rounded-lg bg-red-100 p-3 text-red-700"
        role="alert"
      >
        {{ generalError }}
      </div>

      <div class="flex flex-col gap-4">
        <!-- Role selector: only when teacher self-registration is allowed -->
        <fieldset v-if="data.allowTeacher">
          <legend class="mb-2 font-semibold">{{ t("What do you want to do?") }}</legend>
          <div class="grid gap-4 sm:grid-cols-2">
            <label
              v-for="role in roleOptions"
              :key="role.value"
              class="flex cursor-pointer flex-col items-center gap-2 rounded-lg border-2 p-4 text-center font-semibold transition focus-within:ring-2 focus-within:ring-primary"
              :class="
                form.status === role.value
                  ? 'border-primary bg-primary/10 text-primary'
                  : 'border-gray-25 bg-white text-gray-90 hover:border-primary'
              "
            >
              <input
                v-model="form.status"
                :value="role.value"
                class="sr-only"
                name="status"
                type="radio"
              />
              <BaseIcon
                :icon="role.icon"
                size="big"
              />
              <span>{{ role.label }}</span>
            </label>
          </div>
        </fieldset>

        <div
          v-if="data.twoNamesHelp"
          class="text-sm text-gray-50"
        >
          {{ t("Insert your two names") }}
        </div>

        <template
          v-for="name in nameOrder"
          :key="name"
        >
          <BaseInputText
            form-submitted
            v-if="'lastname' === name"
            id="lastname"
            v-model="form.lastname"
            :error-text="errors.lastname"
            :is-invalid="!!errors.lastname"
            :label="t('Last name')"
            name="lastname"
            required
            show-required-marker
          />
          <BaseInputText
            form-submitted
            v-else
            id="firstname"
            v-model="form.firstname"
            :error-text="errors.firstname"
            :is-invalid="!!errors.firstname"
            :label="t('First name')"
            name="firstname"
            :required="data.firstnameRequired"
            :show-required-marker="data.firstnameRequired"
          />
        </template>

        <!-- Plain text on purpose: a native type="email" would block the form before the server's own message -->
        <BaseInputText
          form-submitted
          id="email"
          v-model="form.email"
          :disabled="data.email.readonly"
          :error-text="errors.email"
          :is-invalid="!!errors.email"
          :label="t('E-mail')"
          name="email"
          :required="data.email.required"
          :show-required-marker="data.email.required"
        />

        <BaseInputText
          form-submitted
          v-if="!data.loginIsEmail"
          id="username"
          v-model="form.username"
          :error-text="errors.username"
          :help-text="t('Your login can only contain letters, numbers and _.-')"
          :is-invalid="!!errors.username"
          :label="t('Username')"
          maxlength="100"
          name="username"
          required
          show-required-marker
        />

        <div>
          <label
            class="mb-1 block font-semibold"
            for="pass1"
            >{{ t("Pass") }} <span class="text-danger">*</span></label
          >
          <Password
            v-model="form.pass1"
            :feedback="false"
            :invalid="!!errors.pass1"
            autocomplete="new-password"
            class="w-full"
            fluid
            input-id="pass1"
            name="pass1"
            toggle-mask
          />
          <small
            v-if="errors.pass1"
            class="p-error block"
            >{{ errors.pass1 }}</small
          >
          <ul
            v-if="data.password.strengthChecker && data.password.rules.length"
            class="mt-2 text-sm"
          >
            <li
              v-for="rule in data.password.rules"
              :key="rule.helpText"
              :class="passwordRuleMet(rule) ? 'text-green-700' : 'text-gray-50'"
            >
              <BaseIcon :icon="passwordRuleMet(rule) ? 'check' : 'alert-circle'" />
              {{ rule.helpText }}
            </li>
          </ul>
          <PasswordCastle
            v-if="data.password.strengthChecker"
            :policy="data.password.policy"
            target="#pass1"
          />
        </div>

        <div>
          <label
            class="mb-1 block font-semibold"
            for="pass2"
            >{{ t("Confirm password") }} <span class="text-danger">*</span></label
          >
          <Password
            v-model="form.pass2"
            :feedback="false"
            :invalid="!!errors.pass2"
            autocomplete="new-password"
            class="w-full"
            fluid
            input-id="pass2"
            name="pass2"
            toggle-mask
          />
          <small
            v-if="errors.pass2"
            class="p-error block"
            >{{ errors.pass2 }}</small
          >
        </div>

        <BaseInputText
          form-submitted
          v-if="data.phone.visible"
          id="phone"
          v-model="form.phone"
          :error-text="errors.phone"
          :is-invalid="!!errors.phone"
          :label="t('Phone')"
          name="phone"
          :required="data.phone.required"
          :show-required-marker="data.phone.required"
        />

        <BaseSelect
          v-if="data.language.visible"
          id="language"
          v-model="form.language"
          :is-invalid="!!errors.language"
          :message-text="errors.language"
          :label="t('Language')"
          name="language"
          option-label="originalName"
          option-value="isocode"
          :options="languageOptions"
          :required="data.language.required"
          :show-required-marker="data.language.required"
        />

        <BaseInputText
          form-submitted
          v-if="data.officialCode.visible"
          id="officialCode"
          v-model="form.officialCode"
          :error-text="errors.officialCode"
          :is-invalid="!!errors.officialCode"
          :label="t('Official code')"
          name="officialCode"
          :required="data.officialCode.required"
          :show-required-marker="data.officialCode.required"
        />

        <BaseInputText
          form-submitted
          v-if="data.dateOfBirthVisible"
          id="dateOfBirth"
          v-model="form.dateOfBirth"
          :error-text="errors.dateOfBirth"
          :is-invalid="!!errors.dateOfBirth"
          :label="t('Date of birth')"
          name="dateOfBirth"
          type="date"
        />

        <BaseInputText
          form-submitted
          v-if="data.addressVisible"
          id="address"
          v-model="form.address"
          :label="t('Address')"
          name="address"
        />

        <!-- Extended profile (rich text) -->
        <div
          v-for="profileField in data.extendedProfile"
          :key="profileField.key"
        >
          <BaseTinyEditor
            v-model="form.extended[profileField.key]"
            :editor-id="'register-' + profileField.key"
            :editor-config="{ height: 200 }"
            compact-toolbar
            :enable-translate-html="false"
            :full-page="false"
            :required="profileField.required"
            :show-required-marker="profileField.required"
            :title="extendedProfileLabel(profileField.key)"
          />
          <small
            v-if="errors[profileField.key]"
            class="p-error block"
            >{{ errors[profileField.key] }}</small
          >
        </div>

        <!-- Extra fields -->
        <ExtraFieldInput
          v-for="field in data.extraFields"
          :key="field.variable"
          v-model="extraValues[field.variable]"
          :error-text="errors['extra_' + field.variable]"
          :field="field"
          :is-invalid="!!errors['extra_' + field.variable]"
        />

        <!-- Conditions to accept -->
        <div
          v-for="condition in data.conditions"
          :key="condition.variable"
        >
          <div
            v-if="condition.textArea"
            class="mb-2 max-h-40 overflow-y-auto rounded-lg border border-gray-25 p-2 text-sm"
          >
            {{ condition.textArea }}
          </div>
          <BaseCheckbox
            :id="'condition-' + condition.variable"
            v-model="conditionsAccepted[condition.variable]"
            :label="condition.displayText"
            :name="'condition-' + condition.variable"
          />
          <small
            v-if="errors['extra_' + condition.variable]"
            class="p-error block"
            >{{ errors["extra_" + condition.variable] }}</small
          >
        </div>

        <!-- Legal terms -->
        <section
          v-if="data.legal"
          class="rounded-lg border border-gray-25 p-3"
        >
          <h2 class="mb-2 font-semibold">{{ t("Terms and Conditions") }}</h2>
          <div class="mb-2 max-h-60 overflow-y-auto text-sm">
            <!-- eslint-disable-next-line vue/no-v-html -- legal text is administrator-authored and purified when saved -->
            <div v-html="data.legal.legalInfo" />
            <div
              v-for="section in data.legal.sections"
              :key="section.title"
              class="mt-3"
            >
              <h3 class="font-semibold">{{ section.title }}</h3>
              <!-- eslint-disable-next-line vue/no-v-html -- idem -->
              <div v-html="section.content" />
            </div>
          </div>
          <BaseCheckbox
            v-if="!data.legal.hideAccept"
            id="legalAccept"
            v-model="form.legalAccept"
            :label="t('I have read and agree to the') + ' ' + t('Terms and Conditions')"
            name="legalAccept"
          />
          <small
            v-if="errors.legalAccept"
            class="p-error block"
            >{{ errors.legalAccept }}</small
          >
        </section>

        <!-- CAPTCHA (same image endpoint and single-use session code as the login form) -->
        <div v-if="data.captcha">
          <img
            :src="captchaUrl"
            alt=""
            class="mb-2 block w-full max-w-[220px] rounded-lg border border-gray-25 bg-white"
          />
          <BaseInputText
            form-submitted
            id="captcha"
            v-model="form.captcha"
            :error-text="errors.captcha"
            :is-invalid="!!errors.captcha"
            :label="t('Enter the letters you see.')"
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

        <!-- Double validation: the first click reveals the confirmation message -->
        <div
          v-if="data.doubleValidation && validated"
          class="rounded-lg bg-blue-100 p-3 text-blue-700"
        >
          {{ t("You confirm that you really want to subscribe to this platform.") }}
        </div>

        <div class="flex gap-2">
          <BaseButton
            v-if="data.doubleValidation && !validated"
            :label="t('Validate')"
            icon="check"
            type="primary"
            @click="validated = true"
          />
          <BaseButton
            v-else
            :disabled="isSubmitting"
            :is-loading="isSubmitting"
            :label="isSubmitting ? t('Registering') : t('Register')"
            icon="user-add"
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
import { useRoute, useRouter } from "vue-router"
import Password from "primevue/password"
import baseService from "../../services/baseService"
import ExtraFieldInput from "../../components/admin/ExtraFieldInput.vue"
import PasswordCastle from "../../components/auth/PasswordCastle.vue"
import RegisterAfter from "../../components/auth/RegisterAfter.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseIcon from "../../components/basecomponents/BaseIcon.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTinyEditor from "../../components/basecomponents/BaseTinyEditor.vue"
import { useRegistrationExtraFields } from "../../composables/auth/registrationExtraFields"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { defaultExtraValue, appendExtraFields } = useRegistrationExtraFields()

const STUDENT = "5"
const COURSEMANAGER = "1"

const isLoading = ref(true)
const isSubmitting = ref(false)
const data = ref(null)
const outcome = ref(null)
const generalError = ref("")
const validated = ref(false)
const captchaStamp = ref(Date.now())

const form = reactive({
  status: STUDENT,
  firstname: "",
  lastname: "",
  email: "",
  username: "",
  pass1: "",
  pass2: "",
  phone: "",
  language: "",
  officialCode: "",
  dateOfBirth: "",
  address: "",
  captcha: "",
  legalAccept: false,
  extended: { competences: "", diplomas: "", teach: "", openarea: "" },
})
const errors = reactive({})
const extraValues = reactive({})
const conditionsAccepted = reactive({})
let invitationHash = ""

const roleOptions = computed(() => [
  { value: STUDENT, label: t("Follow courses"), icon: "account" },
  { value: COURSEMANAGER, label: t("Teach courses"), icon: "account-group" },
])
const nameOrder = computed(() => (data.value?.westernNameOrder ? ["firstname", "lastname"] : ["lastname", "firstname"]))
const languageOptions = computed(() => (Array.isArray(window.languages) ? window.languages : []))
const captchaUrl = computed(() => `/login/captcha/image?ts=${captchaStamp.value}`)

function extendedProfileLabel(key) {
  return {
    competences: t("My competences"),
    diplomas: t("My diplomas"),
    teach: t("What I can teach"),
    openarea: t("My personal open area"),
  }[key]
}

function passwordRuleMet(rule) {
  const matches = form.pass1.match(new RegExp(rule.pattern, "g"))

  return (matches ? matches.length : 0) >= rule.minChar
}

function refreshCaptcha() {
  captchaStamp.value = Date.now()
  form.captcha = ""
}

function clearErrors() {
  Object.keys(errors).forEach((key) => delete errors[key])
  generalError.value = ""
}

async function load() {
  try {
    const response = await baseService.get("/register-data", { ...route.query }, { skipCourseContext: true })

    if (response.redirectUrl) {
      window.location.assign(response.redirectUrl)

      return
    }
    if (response.termsPending) {
      window.location.assign(response.termsUrl)

      return
    }

    data.value = response
    if (response.closed) {
      return
    }

    form.email = response.defaults.email
    form.username = response.defaults.username
    form.phone = response.defaults.phone
    form.language = response.defaults.language
    invitationHash = response.invitation || ""
    for (const field of response.extraFields) {
      extraValues[field.variable] = defaultExtraValue(field)
    }
    for (const condition of response.conditions) {
      conditionsAccepted[condition.variable] = false
    }

    // The invitation token is secret: keep it out of the address bar (and of any Referer) once read.
    if (route.query.invitation) {
      const rest = { ...route.query }
      delete rest.invitation
      router.replace({ query: rest })
    }
  } catch (e) {
    generalError.value = e?.response?.data?.error || t("Error")
  } finally {
    isLoading.value = false
  }
}

function buildFormData() {
  const payload = new FormData()
  const scalar = {
    firstname: form.firstname,
    lastname: form.lastname,
    email: form.email,
    status: data.value.allowTeacher ? form.status : STUDENT,
  }
  if (!data.value.loginIsEmail) {
    scalar.username = form.username
  }
  scalar.pass1 = form.pass1
  scalar.pass2 = form.pass2
  if (data.value.phone.visible) scalar.phone = form.phone
  if (data.value.language.visible) scalar.language = form.language
  if (data.value.officialCode.visible) scalar.officialCode = form.officialCode
  if (data.value.dateOfBirthVisible) scalar.dateOfBirth = form.dateOfBirth
  if (data.value.addressVisible) scalar.address = form.address
  if (data.value.captcha) scalar.captcha = form.captcha
  if (invitationHash) scalar.invitation = invitationHash
  for (const [key, value] of Object.entries(scalar)) {
    payload.set(key, value ?? "")
  }

  for (const profileField of data.value.extendedProfile) {
    payload.set(profileField.key, form.extended[profileField.key] || "")
  }

  if (data.value.legal && !data.value.legal.hideAccept && form.legalAccept) {
    payload.set("legalAccept", "1")
  }

  appendExtraFields(payload, data.value.extraFields, extraValues)

  // QuickForm shape the server expects for a checkbox: extra_<variable>[extra_<variable>] = 1
  for (const condition of data.value.conditions) {
    if (conditionsAccepted[condition.variable]) {
      const key = `extra_${condition.variable}`
      payload.set(`${key}[${key}]`, "1")
    }
  }

  return payload
}

async function onSubmit() {
  if (isSubmitting.value) {
    return
  }
  clearErrors()
  isSubmitting.value = true
  try {
    const response = await baseService.post("/register-submit", buildFormData(), {}, { skipCourseContext: true })

    if (response.redirectUrl) {
      window.location.assign(response.redirectUrl)

      return
    }
    outcome.value = response
    window.scrollTo({ top: 0 })
  } catch (e) {
    const body = e?.response?.data
    if (body?.fieldErrors && "object" === typeof body.fieldErrors) {
      Object.assign(errors, body.fieldErrors)
    }
    generalError.value = body?.error || t("Error")
    validated.value = false
    if (data.value.captcha) {
      refreshCaptcha()
    }
    window.scrollTo({ top: 0 })
  } finally {
    isSubmitting.value = false
  }
}

async function createIntroPage() {
  try {
    const response = await baseService.post("/register-intro-page", {}, {}, { skipCourseContext: true })
    window.location.assign(response.editorUrl)
  } catch (e) {
    generalError.value = e?.response?.data?.error || t("Error")
  }
}

onMounted(load)
</script>
