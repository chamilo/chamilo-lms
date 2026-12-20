<template>
  <div class="p-6 space-y-6">
    <Card>
      <template #header>
        <div class="relative w-full rounded-t-xl bg-gray-20 overflow-hidden">
          <div
            v-if="isFetching"
            class="w-full h-36 sm:h-44 md:h-52 lg:h-60 animate-pulse bg-gray-25"
            aria-hidden="true"
          />
          <div
            v-else-if="hasRealBanner && !imgLoaded"
            class="w-full h-36 sm:h-44 md:h-52 lg:h-60 animate-pulse bg-gray-25"
            aria-hidden="true"
          />
          <img
            v-else-if="hasRealBanner && imgLoaded"
            :src="displaySrc"
            :alt="course.title || 'Course illustration'"
            class="block w-full h-36 sm:h-44 md:h-52 lg:h-60 object-cover object-center"
            referrerpolicy="no-referrer"
          />
          <img
            v-else
            :src="PLACEHOLDER"
            :alt="course.title || 'Course illustration'"
            class="block w-full h-36 sm:h-44 md:h-52 lg:h-60 object-cover object-center"
          />
        </div>
      </template>

      <template #title>
        <h2 class="text-2xl font-semibold text-gray-90">{{ course.title }}</h2>
        <p class="text-sm text-gray-90">{{ course.code }}</p>
        <hr class="mt-4 border-gray-20" />
      </template>

      <template #content>
        <div
          v-if="course.descriptions?.length"
          class="space-y-4"
        >
          <div
            v-for="(item, idx) in course.descriptions"
            :key="idx"
            class="p-4 bg-gray-10 rounded-lg shadow-sm"
          >
            <h4
              class="font-semibold text-gray-90 mb-2"
              dir="auto"
              v-html="displayTranslatedHtml(item.title)"
            ></h4>
            <div
              class="text-gray-90"
              dir="auto"
              v-html="displayTranslatedHtml(item.content)"
            ></div>
          </div>
        </div>
      </template>
    </Card>

    <div class="bg-white p-4 rounded-xl shadow space-y-4">
      <h3 class="text-lg font-medium">{{ t("Search student") }}</h3>

      <div class="grid grid-cols-1 md:grid-cols-3 gap-x-4">
        <BaseInputText
          id="register-student-lastname"
          v-model="form.lastname"
          :label="t('Last name')"
          name="lastname"
        />
        <BaseInputText
          id="register-student-firstname"
          v-model="form.firstname"
          :label="t('First name')"
          name="firstname"
        />
        <BaseInputText
          v-if="extraFieldKey"
          id="register-student-extra-field"
          v-model="dynamicExtraField"
          :label="extraFieldKey"
          :name="extraFieldKey"
        />
      </div>

      <div class="flex items-center gap-4">
        <BaseButton
          :label="t('Search student')"
          icon="search"
          type="primary"
          @click="searchStudent"
        />
        <BaseButton
          :label="t('Create new user')"
          icon="plus"
          type="success"
          @click="showCreateModal = true"
        />
      </div>

      <p
        v-if="platformSessionAdminAccessAllUrls"
        class="text-gray-90 text-sm"
      >
        {{
          t(
            'This list displays users from all access URLs because the setting \"session_admin_access_to_all_users_on_all_urls\" is enabled.',
          )
        }}
      </p>
      <div
        v-if="matches.length"
        class="mt-6 border-t border-gray-25 pt-4"
      >
        <h4 class="font-medium text-gray-90">{{ t("Matching students") }} ({{ matches.length }})</h4>
        <table class="min-w-full text-sm mt-4 border border-gray-25 rounded">
          <thead class="bg-gray-20 text-gray-90 font-medium">
            <tr>
              <th class="px-4 py-2 text-start">{{ t("Full name") }}</th>
              <th class="px-4 py-2 text-start">{{ t("Username") }}</th>
              <th class="px-4 py-2 text-start">{{ t("Active") }}</th>
              <th class="px-4 py-2 text-start">{{ t("Local user") }}</th>
              <th
                v-if="tempPasswordEnabled"
                class="px-4 py-2 text-start"
              >
                {{ t("Temporary password") }}
              </th>
              <th class="px-4 py-2 text-end"></th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-25">
            <tr
              v-for="user in matches"
              :key="user.id"
              class="hover:bg-gray-10 transition-colors"
            >
              <td class="px-4 py-2 text-gray-90">
                {{ user.fullname }}
              </td>
              <td class="px-4 py-2 text-gray-90">
                {{ user.username }}
              </td>
              <td class="px-4 py-2">
                <BaseTag
                  :label="user.isActive ? t('Active') : t('Inactive')"
                  :type="user.isActive ? 'success' : 'danger'"
                  variant="light"
                />
              </td>
              <td class="px-4 py-2">
                <BaseTag
                  :label="user.hasLocalAccess ? t('Local user') : t('External user')"
                  :type="user.hasLocalAccess ? 'success' : 'warning'"
                  variant="light"
                />
              </td>
              <td
                v-if="tempPasswordEnabled"
                class="px-4 py-2"
              >
                <span
                  v-if="user.tempPasswordCode"
                  class="font-mono font-semibold tracking-wider text-gray-90"
                  :title="t('Temporary password valid until {0}', [formatDateTime(user.tempPasswordExpiresAt)])"
                >
                  {{ user.tempPasswordCode }}
                </span>
                <!-- Like "Resend invitation": only for a learner who already has a session with this course. -->
                <BaseButton
                  v-else-if="user.tempPasswordAllowed && user.existingSessionId"
                  :label="t('Generate')"
                  :disabled="generatingCodeFor === user.id"
                  icon="account-key"
                  size="small"
                  type="success"
                  @click="generateTemporaryPassword(user)"
                />
              </td>
              <td class="px-4 py-2 text-end">
                <BaseButton
                  v-if="user.existingSessionId"
                  :label="t('Resend invitation')"
                  icon="send"
                  size="small"
                  type="primary"
                  @click="resendInvitationTo(user)"
                />
                <BaseButton
                  v-else
                  :label="t('Send course invitation')"
                  icon="send"
                  size="small"
                  type="primary"
                  @click="sendCourseTo(user)"
                />
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <BaseMessage
        v-else-if="searchAttempted"
        type="danger"
        variant="light"
      >
        {{ t("User not found") }}
      </BaseMessage>
    </div>

    <BaseDialog
      v-model:is-visible="showCreateModal"
      :title="t('Create new user')"
      :style="{ width: '30rem' }"
    >
      <BaseInputText
        id="register-student-create-firstname"
        v-model="createForm.firstname"
        :label="t('First name')"
        name="create_firstname"
      />
      <BaseInputText
        id="register-student-create-lastname"
        v-model="createForm.lastname"
        :label="t('Last name')"
        name="create_lastname"
      />
      <BaseInputText
        id="register-student-create-email"
        v-model="createForm.email"
        :label="t('E-mail')"
        name="create_email"
      />
      <BaseInputText
        id="register-student-create-password"
        v-model="createForm.password"
        :label="t('Password (leave blank to auto)')"
        name="create_password"
      />
      <BaseInputText
        v-if="extraFieldKey"
        id="register-student-create-extra-field"
        v-model="createForm[extraFieldKey]"
        :label="extraFieldKey"
        :name="`create_${extraFieldKey}`"
      />
      <BaseCheckbox
        id="register-student-create-send-email"
        v-model="createForm.sendEmail"
        :label="t('Send access details to user by email')"
        name="create_send_email"
      />

      <template #footer>
        <BaseButton
          :disabled="createLoading"
          :label="t('Save')"
          icon="save"
          type="success"
          @click="handleCreateUser"
        />
      </template>
    </BaseDialog>
  </div>
</template>

<script setup>
import { computed, ref, watch } from "vue"
import { useRoute } from "vue-router"
import { useI18n } from "vue-i18n"
import Card from "primevue/card"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseDialog from "../../components/basecomponents/BaseDialog.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import BaseTag from "../../components/basecomponents/BaseTag.vue"
import userService from "../../services/userService"
import courseService from "../../services/courseService"
import sessionService from "../../services/sessionService"
import { useNotification } from "../../composables/notification"
import { usePlatformConfig } from "../../store/platformConfig"
import { useTranslatedHtml } from "../../composables/useTranslatedHtml"

const { t } = useI18n()
const { showErrorNotification, showSuccessNotification } = useNotification()
const route = useRoute()
const courseId = parseInt(route.params.courseId, 10)
const PLACEHOLDER = "/img/session_default.svg"
const dynamicExtraField = ref("")
const platformConfigStore = usePlatformConfig()
const extraFieldKey = platformConfigStore.getSetting(
  "workflows.session_admin_user_subscription_search_extra_field_to_search",
)

const isFetching = ref(true)
const course = ref({
  title: "Loading...",
  code: "",
  description: "",
  descriptions: [],
  illustrationUrl: null,
  courseLanguage: "",
})

const { displayTranslatedHtml } = useTranslatedHtml(() => course.value?.courseLanguage)

function normalizeUrl(u) {
  if (!u || typeof u !== "string") return null
  const s = u.trim()
  if (s.startsWith("http://") || s.startsWith("https://") || s.startsWith("/")) return s
  return `/${s.replace(/^\/+/, "")}`
}

const rawBanner = ref(null)
const hasRealBanner = computed(() => !!rawBanner.value)
const imgLoaded = ref(false)
const displaySrc = ref(null)

function preloadImage(src) {
  imgLoaded.value = false
  displaySrc.value = null
  if (!src) return
  const im = new Image()
  im.referrerPolicy = "no-referrer"
  im.onload = () => {
    displaySrc.value = src
    imgLoaded.value = true
  }
  im.onerror = () => {
    rawBanner.value = null
    imgLoaded.value = false
  }
  im.src = src
}

async function loadCourse() {
  isFetching.value = true
  try {
    const data = await courseService.findCourseForSessionAdmin(courseId)
    course.value = {
      id: data.id,
      title: data.title,
      code: data.code,
      description: data.description,
      descriptions: data.descriptions || [],
      illustrationUrl: normalizeUrl(data.illustrationUrl),
      courseLanguage: data.courseLanguage,
    }
    rawBanner.value = normalizeUrl(data.illustrationUrl)
    if (rawBanner.value) {
      preloadImage(rawBanner.value)
    }
  } catch (e) {
    console.error("[RegisterStudent] course load failed:", e)
    rawBanner.value = null
  } finally {
    isFetching.value = false
  }
}

loadCourse()

const createForm = ref({
  firstname: "",
  lastname: "",
  email: "",
  password: "",
  sendEmail: true,
  [extraFieldKey]: "",
})
const createLoading = ref(false)
const platformSessionAdminAccessAllUrls = computed(
  () => platformConfigStore.getSetting("platform.session_admin_access_to_all_users_on_all_urls") === "true",
)

const form = ref({ lastname: "", firstname: "", tempId: "" })
const student = ref(null)
const searchAttempted = ref(false)
const showCreateModal = ref(false)
const matches = ref([])
const tempPasswordEnabled = ref(false)
const generatingCodeFor = ref(null)

async function searchStudent() {
  searchAttempted.value = false
  student.value = null
  matches.value = []

  const filters = {
    lastname: form.value.lastname,
    firstname: form.value.firstname,
    courseId,
    pagination: false,
  }

  if (extraFieldKey && dynamicExtraField.value) {
    filters[`extraFilters[${extraFieldKey}]`] = dynamicExtraField.value
  }

  try {
    const response = await userService.findUsersForSessionAdmin(filters)
    const items = response.items
    tempPasswordEnabled.value = true === response.tempPasswordEnabled

    if (items && items.length > 0) {
      matches.value = items
    } else {
      searchAttempted.value = true
    }
  } catch (e) {
    console.error("[RegisterStudent] search error:", e)
    searchAttempted.value = true
  }
}

async function generateTemporaryPassword(user) {
  generatingCodeFor.value = user.id
  try {
    const { code, expiresAt } = await userService.generateTemporaryPassword(user.id)
    user.tempPasswordCode = code
    user.tempPasswordExpiresAt = expiresAt
  } catch (e) {
    console.error("[RegisterStudent] temporary password error:", e)
    showErrorNotification(t("The temporary password could not be generated."))
  } finally {
    generatingCodeFor.value = null
  }
}

function formatDateTime(iso) {
  return iso ? new Date(iso).toLocaleString() : ""
}

async function sendCourseTo(user) {
  const today = new Date()
  const oneWeekLater = new Date(today)
  oneWeekLater.setDate(today.getDate() + 7)

  const payload = {
    title: `${user.lastname} ${user.firstname} (${user.extra?.[extraFieldKey] || dynamicExtraField.value}) ${course.value.title}`,
    accessStartDate: today.toISOString(),
    accessEndDate: oneWeekLater.toISOString(),
    displayStartDate: today.toISOString(),
    displayEndDate: oneWeekLater.toISOString(),
    coachAccessStartDate: today.toISOString(),
    coachAccessEndDate: oneWeekLater.toISOString(),
    visibility: 1,
    duration: 0,
    showDescription: false,
    validityInDays: 0,
    copyEvaluation: true,
    courseIds: [courseId],
    studentIds: [user.id],
    tutorIds: [],
  }

  try {
    const session = await sessionService.createWithCoursesAndUsers(payload)
    await sessionService.sendCourseNotification(session.id, user.id)
    await searchStudent()
    showSuccessNotification(`${t("Course sent to")} ${user.email}`)
  } catch (e) {
    console.error(e)
    showErrorNotification(t("An error occurred while sending the course"))
  }
}

async function resendInvitationTo(user) {
  try {
    await sessionService.resendInvitation(user.existingSessionId, user.id, courseId)
    await sessionService.sendCourseNotification(user.existingSessionId, user.id)
    await searchStudent()
    showSuccessNotification(`${t("Invitation resent to")} ${user.email}`)
  } catch (e) {
    console.error(e)
    showErrorNotification(t("An error occurred while sending the course"))
  }
}

async function handleCreateUser() {
  if (createLoading.value) return
  createLoading.value = true

  const pwd = createForm.value.password || randomPassword()
  const loginIsEmail = platformConfigStore.getSetting("profile.login_is_email") === "true"
  const username = loginIsEmail
    ? createForm.value.email
    : slugify(`${createForm.value.firstname}.${createForm.value.lastname}`)

  const payload = {
    username,
    email: createForm.value.email,
    firstname: createForm.value.firstname,
    lastname: createForm.value.lastname,
    password: pwd,
    sendEmail: createForm.value.sendEmail,
    checkEmailDuplicates: true,
  }

  if (extraFieldKey && createForm.value[extraFieldKey]) {
    payload.extraFields = {
      [extraFieldKey]: createForm.value[extraFieldKey],
    }
  }

  try {
    const newUser = await userService.createOnAccessUrl(window.access_url_id || 1, payload)
    if (extraFieldKey && createForm.value[extraFieldKey]) {
      newUser.extra = {
        [extraFieldKey]: createForm.value[extraFieldKey],
      }
    } else {
      newUser.extra = {}
    }

    showCreateModal.value = false
    showSuccessNotification(t("User created") + `: ${newUser.email}\n${t("Password")}: ${pwd}`)
    newUser.isActive = true
    newUser.hasLocalAccess = true
    matches.value.unshift(newUser)
  } catch (e) {
    console.error(e)
    const errorKey = e?.response?.data?.error ?? e?.response?.data?.detail ?? ""
    if (errorKey === "username_already_exists") {
      showErrorNotification(t("A user with this username already exists"))
    } else if (errorKey === "email_already_exists") {
      showErrorNotification(t("This email is already in use on the platform."))
    } else {
      showErrorNotification(t("Could not create user"))
    }
  } finally {
    createLoading.value = false
  }
}

watch(showCreateModal, (val) => {
  if (val) {
    createForm.value = {
      firstname: "",
      lastname: "",
      email: "",
      password: "",
      sendEmail: true,
      [extraFieldKey]: "",
    }
  }
})

function slugify(str) {
  return str
    .toString()
    .trim()
    .toLowerCase()
    .normalize("NFD")
    .replace(/[\u0300-\u036f]/g, "")
    .replace(/\s+/g, ".")
    .replace(/[^a-z0-9.]/g, "")
}

function randomPassword(len = 10) {
  return Math.random().toString(36).slice(-len)
}
</script>
