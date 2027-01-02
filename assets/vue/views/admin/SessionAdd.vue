<template>
  <div class="flex flex-col gap-6">
    <SectionHeader
      v-if="!editId"
      :title="t('Add a training session')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        only-icon
        size="small"
        type="tertiary-alternative-text"
        :route="{ name: 'AdminSessionList' }"
      />
      <BaseButton
        v-if="data?.extraFields.legacyRequired || templateRequiresLegacy"
        id="session-add-legacy"
        :label="t('Legacy editor')"
        icon="pencil"
        only-icon
        size="small"
        :to-url="legacyUrl"
        type="secondary-text"
      />
    </SectionHeader>
    <div
      v-if="!editId"
      class="grid w-full grid-cols-1 gap-2 rounded-lg border border-gray-20 bg-gray-10 p-3 text-sm sm:grid-cols-3"
    >
      <div class="font-semibold text-primary">1. {{ t("Session information") }}</div>
      <div class="text-gray-90">2. {{ t("Courses") }}</div>
      <div class="text-gray-90">3. {{ t("Users") }}</div>
    </div>
    <p
      v-if="loading"
      role="status"
    >
      {{ t("Loading...") }}
    </p>
    <Message
      v-if="error"
      severity="error"
      :closable="false"
      >{{ error }}</Message
    >
    <Message
      v-if="data?.extraFields.legacyRequired || templateRequiresLegacy"
      severity="warn"
      :closable="false"
    >
      {{ t("Use the legacy form for this configuration.") }}
    </Message>
    <div
      v-if="editId && data?.extraFields.legacyRequired"
      class="flex w-full justify-end"
    >
      <BaseButton
        id="session-add-legacy"
        :label="t('Legacy editor')"
        icon="pencil"
        :to-url="legacyUrl"
        type="tertiary-alternative"
      />
    </div>
    <form
      v-if="data && !data.extraFields.legacyRequired && !createdId"
      :inert="Boolean(editId && saving)"
      class="flex w-full flex-col gap-6"
      @submit.prevent="submit"
    >
      <Fieldset :legend="t('Session information')">
        <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
          <BaseInputText
            id="title"
            v-model="form.title"
            name="title"
            :label="t('Session name')"
            maxlength="150"
            required
            show-required-marker
          />
          <BaseAutocomplete
            id="coach_username"
            v-model="form.coach_ids"
            :label="t('Tutor name')"
            :search="searchCoaches"
            option-label="label"
            is-multiple
            :disabled="data.selfCoachOnly"
          />
          <p class="text-sm text-gray-90 md:col-span-2">
            {{
              t(
                "Session tutors are coordinators for the session and can act as tutors for each course in the session. Only users with the teacher role can be selected as session tutors.",
              )
            }}
          </p>
        </div>
      </Fieldset>
      <BaseAdvancedSettingsButton
        id="session-add-advanced"
        v-model="advanced"
      >
        <div class="flex flex-col gap-5">
          <div
            v-if="!editId"
            class="flex flex-col gap-3"
          >
            <BaseAutocomplete
              id="session_template"
              v-model="templateChoice"
              :label="t('Session template')"
              :search="searchTemplates"
              option-label="label"
              :disabled="saving || templateLoading"
              @item-select="loadTemplate"
            />
            <div
              v-if="templateId || templateRequiresLegacy"
              class="flex justify-end"
            >
              <BaseButton
                :label="t('Clear selection')"
                icon="close"
                type="tertiary-alternative"
                :disabled="saving || templateLoading"
                @click="clearTemplate"
              />
            </div>
          </div>
          <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
            <BaseSelect
              id="session_category"
              v-model="form.session_category"
              name="session_category"
              :label="t('Sessions categories')"
              :options="data.categories"
              filter
            />
            <BaseSelect
              id="status"
              v-model="form.status"
              name="status"
              :label="t('Session status')"
              :options="statusOptions"
            />
            <BaseSelect
              id="session_visibility"
              v-model="form.session_visibility"
              name="session_visibility"
              :label="t('Visibility after end date')"
              :options="visibilityOptions"
            />
            <BaseAutocomplete
              id="parent_id"
              v-model="form.parent"
              :label="t('Parent session')"
              :search="searchParents"
              option-label="label"
              :disabled="Boolean(data.parentReadOnly)"
            />
            <div class="md:col-span-2">
              <BaseTinyEditor
                editor-id="description"
                :enable-image-map="false"
                v-model="form.description"
                :title="t('Description')"
                compact-toolbar
                :full-page="false"
              />
            </div>
            <BaseCheckbox
              id="show_description"
              v-model="form.show_description"
              name="show_description"
              :label="t('Show description')"
            />
          </div>
          <div class="flex flex-col gap-4">
            <BaseRadioButtons
              v-model="form.access_mode"
              name="access"
              :title="t('Access')"
              :options="accessOptions"
            />
            <template v-if="form.access_mode === 'duration'">
              <BaseInputText
                id="duration"
                v-model="form.duration"
                name="duration"
                type="number"
                min="1"
                max="2147483647"
                step="1"
                :label="t('Session duration')"
                required
              />
              <p class="text-sm text-gray-90">
                {{
                  t(
                    "The session duration allows you to set a number of days of access starting from the first access date of the user to the session. This way, you can set a session to 'last for 15 days' instead of starting at a fixed date for all students.",
                  )
                }}
              </p>
            </template>
            <div
              v-else
              class="grid grid-cols-1 gap-4 md:grid-cols-2"
            >
              <div
                v-for="date in dateFields"
                :key="date.name"
                class="min-w-0"
              >
                <div class="flex items-start gap-2">
                  <div class="min-w-0 flex-1">
                    <BaseInputText
                      v-if="requiresNativeDate(date.name)"
                      :id="date.name"
                      v-model="form[date.name]"
                      :name="date.name"
                      type="datetime-local"
                      :label="t(date.label)"
                      :disabled="saving || templateLoading"
                      :is-invalid="Boolean(dateErrors[date.name])"
                      :error-text="dateErrors[date.name] || ''"
                      form-submitted
                    />
                    <BaseCalendar
                      v-else
                      :id="date.name"
                      :model-value="calendarDates[date.name]"
                      :label="t(date.label)"
                      :disabled="saving || templateLoading"
                      :is-invalid="Boolean(dateErrors[date.name])"
                      :error-text="dateErrors[date.name] || ''"
                      show-time
                      @update:model-value="setCalendarDate(date.name, $event)"
                    />
                  </div>
                  <BaseButton
                    :id="`clear_${date.name}`"
                    :label="`${t('Clear')}: ${t(date.label)}`"
                    icon="close"
                    only-icon
                    type="tertiary-alternative"
                    :disabled="saving || templateLoading || !form[date.name]"
                    @click="form[date.name] = ''"
                  />
                </div>
                <p class="text-sm text-gray-90">{{ t(date.help) }}</p>
              </div>
            </div>
          </div>
          <Fieldset
            v-if="data.subscriptionRequests"
            :legend="t('Subscription requests')"
          >
            <div class="grid grid-cols-1 gap-x-4 md:grid-cols-2">
              <!-- No wrapper: as an only child the field would lose its bottom margin. -->
              <BaseSelect
                id="subscription_request_mode"
                v-model="form.subscription_request_mode"
                class="md:col-span-2"
                name="subscription_request_mode"
                :label="t('Subscription request')"
                :options="subscriptionModeOptions"
              />
              <BaseInputText
                id="seats"
                v-model="form.seats"
                name="seats"
                type="number"
                min="0"
                step="1"
                :label="t('Seats')"
              />
              <BaseInputText
                id="teaching_hours"
                v-model="form.teaching_hours"
                name="teaching_hours"
                type="number"
                min="0"
                step="1"
                :label="t('Teaching hours')"
              />
              <BaseInputText
                id="cost"
                v-model="form.cost"
                name="cost"
                type="number"
                min="0"
                step="0.01"
                :label="t('Cost')"
              />
              <BaseAutocomplete
                v-if="data.subscriptionRequests.requireInduction"
                id="induction_session"
                v-model="form.induction_session"
                name="induction_session"
                :label="t('Induction session')"
                :search="searchInductionSessions"
                option-label="label"
              />
              <div class="md:col-span-2">
                <BaseTextArea
                  id="subscription_terms"
                  v-model="form.subscription_terms"
                  name="subscription_terms"
                  :label="t('Terms the learner has to accept')"
                />
              </div>
            </div>
          </Fieldset>
          <Fieldset :legend="t('Notifications')">
            <div class="flex flex-col gap-3">
              <BaseCheckbox
                id="send_subscription_notification"
                v-model="form.send_subscription_notification"
                name="send_subscription_notification"
                :label="t('Send an email when a user being subscribed to session')"
              />
              <BaseCheckbox
                id="notify_boss"
                v-model="form.notify_boss"
                name="notify_boss"
                :label="t('Notify subscription of user to student boss')"
              />
            </div>
          </Fieldset>
          <Fieldset :legend="t('Image')">
            <SessionEditPicture
              v-model="picture"
              v-model:delete-picture="deletePicture"
              :current-url="editId ? data.pictureUrl || '' : templatePictureUrl"
              :disabled="saving"
              @busy="pictureBusy = $event"
            />
          </Fieldset>
          <Fieldset
            v-if="data.extraFields.fields.length"
            :legend="t('Extra fields')"
          >
            <div class="grid grid-cols-1 items-start gap-4 md:grid-cols-2">
              <div
                v-for="field in data.extraFields.fields"
                :key="field.variable"
                class="min-w-0"
                :class="{ 'md:col-span-2': [2, 3, 8, 9, 10, 13, 16, 18, 24, 25, 26, 27].includes(field.valueType) }"
              >
                <ExtraFieldInput
                  v-model="extraValues[field.variable]"
                  :field="field"
                  :disabled="field.readOnly"
                  :is-invalid="Boolean(fieldErrors[field.variable])"
                  :error-text="fieldErrors[field.variable] || ''"
                />
              </div>
            </div>
          </Fieldset>
          <Fieldset
            v-if="data.reinscription || data.replication"
            :legend="t('Session settings')"
          >
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
              <BaseInputText
                v-if="data.reinscription"
                id="days_to_reinscription"
                v-model="form.days_to_reinscription"
                name="days_before_finishing_for_reinscription"
                type="number"
                min="0"
                max="99999"
                step="1"
                :label="t('Days before finishing for re-enrollment')"
              />
              <BaseInputText
                v-if="data.replication"
                id="days_to_new_repetition"
                v-model="form.days_to_new_repetition"
                name="days_before_finishing_to_create_new_repetition"
                type="number"
                min="0"
                max="99999"
                step="1"
                :label="t('Days before finishing automated creation of new repetitions')"
              />
              <BaseInputText
                id="validity_in_days"
                v-model="form.validity_in_days"
                name="validity_in_days"
                type="number"
                min="0"
                max="365"
                step="1"
                :label="t('Validity (days)')"
              />
              <BaseCheckbox
                id="last_repetition"
                v-model="form.last_repetition"
                name="last_repetition"
                :label="t('Last repetition')"
              />
            </div>
          </Fieldset>
        </div>
      </BaseAdvancedSettingsButton>
      <Message
        v-if="uncertain"
        severity="warn"
        :closable="false"
        >{{
          t(
            editId
              ? "The selection has changed. Reload before saving."
              : "Session creation may have completed. Check the session list before retrying.",
          )
        }}</Message
      >
      <LayoutFormButtons class="flex-wrap">
        <BaseButton
          :label="t('Cancel')"
          icon="close"
          type="tertiary-alternative"
          :disabled="saving"
          @click="cancel"
        />
        <BaseButton
          id="session-add-submit"
          name="session_add_submit"
          :label="t(editId ? 'Save' : 'Next step')"
          :icon="editId ? 'save' : 'arrow-right'"
          type="success"
          is-submit
          :is-loading="saving"
          :disabled="
            saving || uncertain || templateLoading || templateRequiresLegacy || pictureBusy || !form.title.trim()
          "
        />
      </LayoutFormButtons>
    </form>
    <div
      v-if="createdId"
      class="flex w-full flex-col gap-4"
    >
      <Message
        v-if="imageWarning"
        severity="warn"
        :closable="false"
        >{{
          t(
            editId
              ? "The session was updated, but the image could not be saved."
              : "Session created, but the image could not be saved.",
          )
        }}</Message
      >
      <LayoutFormButtons class="flex-wrap">
        <BaseButton
          :label="t(editId ? 'Session overview' : 'Next step')"
          :icon="editId ? 'back' : 'arrow-right'"
          type="success"
          :route="editId ? overviewRoute : undefined"
          :to-url="editId ? undefined : nextUrl(createdId)"
        />
      </LayoutFormButtons>
    </div>
  </div>
</template>

<script setup>
import { computed, nextTick, onMounted, reactive, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRouter } from "vue-router"
import Fieldset from "primevue/fieldset"
import Message from "primevue/message"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import LayoutFormButtons from "../../components/layout/LayoutFormButtons.vue"
import BaseAdvancedSettingsButton from "../../components/basecomponents/BaseAdvancedSettingsButton.vue"
import BaseAutocomplete from "../../components/basecomponents/BaseAutocomplete.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCalendar from "../../components/basecomponents/BaseCalendar.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseRadioButtons from "../../components/basecomponents/BaseRadioButtons.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTinyEditor from "../../components/basecomponents/BaseTinyEditor.vue"
import ExtraFieldInput from "../../components/admin/ExtraFieldInput.vue"
import BaseTextArea from "../../components/basecomponents/BaseTextArea.vue"
import baseService from "../../services/baseService"
import SessionEditPicture from "./SessionEditPicture.vue"

const props = defineProps({ editId: { type: Number, default: 0 } })
const emit = defineEmits(["dirty", "busy"])
const { t, te } = useI18n()
const router = useRouter()
const data = ref(null)
const loading = ref(true)
const saving = ref(false)
const uncertain = ref(false)
const createdId = ref(0)
const imageWarning = ref(false)
const error = ref("")
const advanced = ref(false)
const picture = ref(null)
const deletePicture = ref(false)
const pictureBusy = ref(false)
const overviewRoute = computed(() => ({ name: "AdminSessionOverview", query: { id_session: String(props.editId) } }))
const editEndpoint = computed(() => `/admin/session-edit-data/${props.editId}`)
let initialSnapshot = ""
const initialDates = ref({})
let initialExtra = {}
const templateChoice = ref("")
const templateId = ref(null)
const templatePictureUrl = ref("")
const templateLoading = ref(false)
let initialData = null
const templateRequiresLegacy = ref(false)
const extraValues = reactive({})
const fieldErrors = reactive({})
const requestConfig = { skipCourseContext: true }
const context = { cid: 0, sid: 0, gid: 0 }
const form = reactive({
  title: "",
  coach_ids: [],
  session_category: 0,
  status: 1,
  description: "",
  show_description: false,
  session_visibility: 1,
  access_mode: "dates",
  duration: "",
  access_start_date: "",
  access_end_date: "",
  display_start_date: "",
  display_end_date: "",
  coach_access_start_date: "",
  coach_access_end_date: "",
  send_subscription_notification: false,
  notify_boss: false,
  parent: "",
  days_to_reinscription: "",
  days_to_new_repetition: "",
  validity_in_days: "",
  last_repetition: false,
  subscription_request_mode: 0,
  seats: "",
  teaching_hours: "",
  cost: "",
  subscription_terms: "",
  induction_session: "",
})
const subscriptionModeOptions = computed(() => [
  { value: 0, label: t("No request: learners are subscribed as usual") },
  { value: 1, label: t("Request approved by an administrator") },
  { value: 2, label: t("Request approved by the student boss, then by an administrator") },
])
const dateFields = [
  { name: "access_start_date", label: "Access start date", help: "Date on which the session is made available to all" },
  { name: "access_end_date", label: "Access end date", help: "Date on which the session is closed" },
  {
    name: "display_start_date",
    label: "Start date to display",
    help: "Date that will be shown in the session information as the date on which the session starts",
  },
  {
    name: "display_end_date",
    label: "End date to display",
    help: "Date that will be shown in the session information as the date on which the session ends",
  },
  {
    name: "coach_access_start_date",
    label: "Access start date for tutors",
    help: "Date on which the session is made available to tutors, so they can prepare it before the students get connected",
  },
  {
    name: "coach_access_end_date",
    label: "Access end date for tutors",
    help: "Date on which the session is closed to tutors. The additional delay will allow them to export all relevant tracking information",
  },
]
const calendarDates = computed(() =>
  Object.fromEntries(dateFields.map(({ name }) => [name, sessionCalendarDate(form[name])])),
)
function invalidSessionDateEnds(fields, original = {}) {
  if (fields.access_mode !== "dates") return []
  const normalized = (value) => (value || "").replace("T", " ")
  const pairs = [
    ["access_start_date", "access_end_date"],
    ["display_start_date", "display_end_date"],
    ["coach_access_start_date", "coach_access_end_date"],
  ]
  return pairs.flatMap(([start, end]) => {
    const first = normalized(fields[start])
    const last = normalized(fields[end])
    const unchanged =
      original[start] != null &&
      original[end] != null &&
      first === normalized(original[start]) &&
      last === normalized(original[end])
    return first && last && !unchanged && first >= last ? [end] : []
  })
}
const dateErrors = computed(() =>
  Object.fromEntries(
    invalidSessionDateEnds(form, props.editId ? initialDates.value : {}).map((name) => [
      name,
      t("Start date must be before the end date"),
    ]),
  ),
)
const accessOptions = computed(() => [
  { value: "dates", label: t("By dates") },
  { value: "duration", label: t("By duration") },
])
const visibilityOptions = computed(() => [
  { value: 1, label: t("Read only") },
  { value: 2, label: t("Accessible") },
  { value: 3, label: t("Not accessible") },
])
const statusOptions = computed(() => {
  const options = data.value?.statuses || []
  return form.status === 0 ? [{ value: 0, label: t("No status") }, ...options] : options
})
const legacyUrl = computed(() =>
  props.editId
    ? `/main/session/session_edit.php?id=${props.editId}&legacy=1`
    : `/main/session/session_add.php?legacy=1${templateId.value ? `&fromSessionId=${templateId.value}` : ""}`,
)

function initializeExtraFields(configuration) {
  Object.keys(extraValues).forEach((key) => delete extraValues[key])
  for (const field of configuration.fields) {
    let value = field.initialValue
    if (field.valueType === 6 && typeof value === "string" && /^\d{4}-\d{2}-\d{2}$/.test(value)) {
      value = `${value}T00:00:00`
    } else if (field.valueType === 7 && typeof value === "string") {
      value = value.replace(" ", "T")
    }
    extraValues[field.variable] = value
  }
}

function showError(exception) {
  const message = exception?.response?.data?.error || "Error"
  error.value = typeof message === "string" && te(message) ? t(message) : String(message)
}

onMounted(async () => {
  try {
    const response = await baseService.get(
      props.editId ? editEndpoint.value : "/admin/session-add-data",
      context,
      requestConfig,
    )
    data.value = response
    initialData = response.extraFields
    if (props.editId) {
      initialDates.value = Object.fromEntries(dateFields.map(({ name }) => [name, response.fields[name]]))
      Object.assign(form, response.fields)
      initializeExtraFields(response.extraFields)
      initialExtra = Object.fromEntries(Object.entries(extraValues).map(([key, value]) => [key, JSON.stringify(value)]))
      initialSnapshot = snapshot()
      advanced.value = true
      return
    }
    form.coach_ids = [response.defaultCoach]
    form.status = response.statuses[0]?.value ?? 1
    form.access_start_date = response.localNow
    form.display_start_date = response.localNow
    initializeExtraFields(response.extraFields)
    // Extra fields must be visible when configured, including their defaults.
    advanced.value = response.extraFields.fields.length > 0
  } catch (exception) {
    showError(exception)
  } finally {
    loading.value = false
  }
})

function search(type, query) {
  return baseService.get(
    props.editId ? `/admin/session-edit-search-data/${props.editId}` : "/admin/session-add-search-data",
    { ...context, type, q: query },
    requestConfig,
  )
}
function snapshot() {
  return JSON.stringify([form, extraValues])
}
watch(
  [form, extraValues, picture, deletePicture],
  () => {
    if (props.editId && initialSnapshot)
      emit("dirty", snapshot() !== initialSnapshot || Boolean(picture.value) || deletePicture.value)
  },
  { deep: true },
)
watch([saving, pictureBusy], () => emit("busy", saving.value || pictureBusy.value))
function searchCoaches(query) {
  return search("coaches", query)
}
function searchTemplates(query) {
  return search("templates", query)
}
function searchInductionSessions(query) {
  return search("induction", query)
}
function searchParents(query) {
  return search("parents", query)
}

async function loadTemplate(event) {
  const id = event.value?.id
  if (!id || saving.value || templateLoading.value) return
  templateLoading.value = true
  error.value = ""
  templateRequiresLegacy.value = false
  try {
    const response = await baseService.get(`/admin/session-add-template-data/${id}`, context, requestConfig)
    templateId.value = id
    if (response.legacyRequired) {
      templateRequiresLegacy.value = true
      return
    }
    picture.value = null
    deletePicture.value = false
    templatePictureUrl.value = response.pictureUrl || ""
    Object.assign(form, response.fields)
    data.value.extraFields = response.extraFields
    initializeExtraFields(response.extraFields)
  } catch (exception) {
    templateRequiresLegacy.value = true
    templateId.value = null
    showError(exception)
  } finally {
    templateLoading.value = false
  }
}

function clearTemplate() {
  templateChoice.value = ""
  templateId.value = null
  templatePictureUrl.value = ""
  deletePicture.value = false
  templateRequiresLegacy.value = false
  error.value = ""
  Object.assign(form, {
    coach_ids: [data.value.defaultCoach],
    session_category: 0,
    status: data.value.statuses[0]?.value ?? 1,
    description: "",
    show_description: false,
    session_visibility: 1,
    access_mode: "dates",
    duration: "",
    access_start_date: data.value.localNow,
    access_end_date: "",
    display_start_date: data.value.localNow,
    display_end_date: "",
    coach_access_start_date: "",
    coach_access_end_date: "",
    send_subscription_notification: false,
    notify_boss: false,
    parent: "",
    days_to_reinscription: "",
    days_to_new_repetition: "",
    validity_in_days: "",
    last_repetition: false,
    subscription_request_mode: 0,
    seats: "",
    teaching_hours: "",
    cost: "",
    subscription_terms: "",
    induction_session: "",
  })
  picture.value = null
  data.value.extraFields = initialData
  initializeExtraFields(initialData)
}
function cancel() {
  router.push(props.editId ? overviewRoute.value : { name: "AdminSessionList" })
}
function nextUrl(id) {
  return `/admin/session-add-courses?id_session=${id}&add=1`
}

// Session endpoints expect platform-local wall-clock strings, not UTC ISO timestamps.
function sessionCalendarDate(value) {
  if (!value) return null
  const date = new Date(value)
  return Number.isNaN(date.getTime()) ? null : date
}
function sessionCalendarValue(value) {
  return value instanceof Date && !Number.isNaN(value.getTime()) ? localDate(value, true).replace(" ", "T") : ""
}
function requiresNativeDate(name) {
  // A browser DST gap can make a valid platform-local time unrepresentable as a Date.
  // Keep the existing text control for that value rather than silently changing its time.
  return Boolean(form[name] && sessionCalendarValue(calendarDates.value[name]) !== form[name])
}
function setCalendarDate(name, value) {
  if (value === null) {
    form[name] = ""
  } else if (value instanceof Date && !Number.isNaN(value.getTime())) {
    form[name] = sessionCalendarValue(value)
  }
}

function localDate(value, includeTime) {
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return String(value)
  const pad = (n) => String(n).padStart(2, "0")
  const day = `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`
  return includeTime ? `${day} ${pad(date.getHours())}:${pad(date.getMinutes())}` : day
}

function appendExtraFields(payload) {
  for (const field of data.value.extraFields.fields) {
    if (field.readOnly || field.valueType === 9) continue
    const key = `extra_${field.variable}`
    const value = extraValues[field.variable]
    if (props.editId) {
      if (JSON.stringify(value) === initialExtra[field.variable]) continue
      payload.append("changed_extra_fields[]", field.variable)
    }
    if ([24, 25].includes(field.valueType)) {
      const [address, coordinates] = Array.isArray(value) ? value : [value || "", ""]
      if (address) payload.set(key, address)
      if (coordinates) payload.set(`${key}_coordinates`, coordinates)
    } else if ([8, 26, 27].includes(field.valueType)) {
      const [first, second, third] = Array.isArray(value) ? value : ["", "", ""]
      if (first || second || third) {
        payload.set(`${key}[${key}]`, first || "")
        payload.set(`${key}[${key}_second]`, second || "")
        if (field.valueType === 27) payload.set(`${key}[${key}_third]`, third || "")
      }
    } else if ([16, 18].includes(field.valueType)) {
      if (value instanceof File) payload.set(key, value, value.name)
      else if (value?.remove) payload.set(`${key}_remove`, "1")
    } else if ([6, 7].includes(field.valueType)) {
      if (value) payload.set(key, localDate(value, field.valueType === 7))
    } else if (Array.isArray(value)) {
      value.forEach((entry) => payload.append(`${key}[]`, String(entry)))
    } else if (value !== null && value !== undefined && value !== "") {
      payload.set(key, String(value))
    }
  }
}

function buildPayload() {
  const payload = new FormData()
  for (const [key, value] of Object.entries(form)) {
    if (key === "coach_ids" || key === "parent" || key === "induction_session") continue
    payload.set(key, typeof value === "boolean" ? (value ? "1" : "0") : String(value ?? ""))
  }
  form.coach_ids.forEach((coach) => payload.append("coach_ids[]", String(coach.id)))
  if (form.parent?.id) payload.set("parent_id", String(form.parent.id))
  payload.set("induction_session_id", form.induction_session?.id ? String(form.induction_session.id) : "")
  if (templateId.value) {
    payload.set("template_id", String(templateId.value))
    payload.set("delete_picture", deletePicture.value ? "1" : "0")
  }
  if (picture.value) payload.set("picture", picture.value)
  if (props.editId) {
    payload.set("revision", data.value.revision)
    payload.set("delete_picture", deletePicture.value ? "1" : "0")
  }
  appendExtraFields(payload)
  return payload
}

async function submit() {
  if (
    saving.value ||
    uncertain.value ||
    templateRequiresLegacy.value ||
    templateLoading.value ||
    pictureBusy.value ||
    createdId.value
  )
    return
  error.value = ""
  const invalidDate = Object.keys(dateErrors.value)[0]
  if (invalidDate) {
    advanced.value = true
    await nextTick()
    const input = document.getElementById(invalidDate)
    input?.scrollIntoView({ block: "center" })
    input?.focus({ preventScroll: true })
    return
  }
  saving.value = true
  Object.keys(fieldErrors).forEach((key) => delete fieldErrors[key])
  try {
    const response = await baseService.post(
      props.editId ? editEndpoint.value : "/admin/session-add-action",
      buildPayload(),
      {},
      { ...requestConfig, params: context },
    )
    createdId.value = response.id
    imageWarning.value = Boolean(response.warning)
    if (props.editId) {
      initialSnapshot = snapshot()
      emit("dirty", false)
      emit("busy", false)
      if (!response.warning) await router.push(overviewRoute.value)
    } else if (!response.warning) window.location.assign(nextUrl(response.id))
  } catch (exception) {
    const response = exception?.response
    if (response?.data?.fieldErrors) {
      Object.assign(fieldErrors, response.data.fieldErrors)
      advanced.value = true
    }
    uncertain.value =
      !response ||
      response.status >= 500 ||
      Boolean(response?.data?.creationUncertain) ||
      Boolean(props.editId && response.status === 409)
    showError(exception)
  } finally {
    saving.value = false
  }
}
</script>
