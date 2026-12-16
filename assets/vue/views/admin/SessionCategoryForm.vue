<script setup>
import { computed, ref, watch } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCalendar from "../../components/basecomponents/BaseCalendar.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import LayoutFormButtons from "../../components/layout/LayoutFormButtons.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const route = useRoute()
const router = useRouter()
const id = computed(() => Number(route.params.id || 0))
const endpoint = computed(() => `/admin/session-category-data/form/${id.value}`)
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const state = ref(null)
const fields = ref(null)
const loading = ref(false)
const saving = ref(false)
const uncertain = ref(false)
const error = ref("")
let sequence = 0
const back = computed(() => ({
  name: state.value?.canList === false ? "AdminSessionList" : "AdminSessionCategoryList",
}))
const dirty = computed(() => !!state.value && JSON.stringify(fields.value) !== JSON.stringify(state.value.fields))

// Category dates are calendar days, not UTC timestamps.
function formatDateOnly(date) {
  if (!(date instanceof Date) || Number.isNaN(date.getTime())) return null
  const pad = (value) => String(value).padStart(2, "0")
  return `${String(date.getFullYear()).padStart(4, "0")}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`
}
function parseDateOnly(value) {
  if (typeof value !== "string" || !/^\d{4}-\d{2}-\d{2}$/.test(value) || Number(value.slice(0, 4)) < 1000) return null
  const date = new Date(`${value}T00:00:00`)
  return formatDateOnly(date) === value ? date : null
}
function calendarModel(key) {
  return computed({
    get() {
      const value = fields.value?.[key]
      return parseDateOnly(value) ?? (value || null)
    },
    set(value) {
      if (fields.value) {
        fields.value[key] = value instanceof Date ? (formatDateOnly(value) ?? "Invalid date") : value || null
      }
    },
  })
}
const startDate = calendarModel("date_start")
const endDate = calendarModel("date_end")
const dateErrors = computed(() => {
  if (!fields.value) return { start: "", end: "" }
  const { date_start: start, date_end: end } = fields.value
  const validStart = Boolean(parseDateOnly(start))
  const validEnd = Boolean(parseDateOnly(end))
  return {
    start: validStart ? "" : t("Invalid start date was given."),
    end: end
      ? !validEnd
        ? t("Invalid end date was given.")
        : validStart && start >= end
          ? t("The first date should be before the end date")
          : ""
      : "",
  }
})
const datesInvalid = computed(() => Boolean(dateErrors.value.start || dateErrors.value.end))

async function load() {
  const current = ++sequence
  state.value = null
  fields.value = null
  error.value = ""
  uncertain.value = false
  loading.value = true
  try {
    const response = await baseService.get(endpoint.value, context, config)
    if (current !== sequence) return
    state.value = response
    fields.value = { ...response.fields }
  } catch (exception) {
    if (current === sequence)
      error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    if (current === sequence) loading.value = false
  }
}
function navigate() {
  if (saving.value) return
  const destination = back.value
  if (dirty.value)
    requireConfirmation({ message: t("Discard unsaved selections?"), accept: () => router.push(destination) })
  else router.push(destination)
}
async function save() {
  if (!fields.value || saving.value || uncertain.value || datesInvalid.value) return
  const current = sequence
  const destination = back.value
  error.value = ""
  saving.value = true
  try {
    await baseService.post(
      endpoint.value,
      { ...fields.value, revision: state.value.revision },
      {},
      { ...config, params: context },
    )
    if (current === sequence) await router.push(destination)
  } catch (exception) {
    if (current !== sequence) return
    uncertain.value = !exception?.response || exception.response.status === 409 || exception.response.status >= 500
    error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    saving.value = false
  }
}
watch(id, load, { immediate: true })
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="t(id ? 'Edit session category' : 'Add category')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        type="tertiary-alternative-text"
        only-icon
        :disabled="saving"
        @click="navigate"
        size="small"
      />
    </SectionHeader>
    <Message
      v-if="error"
      severity="error"
      :closable="false"
      >{{ error }}</Message
    >
    <p
      v-if="loading"
      role="status"
    >
      {{ t("Loading...") }}
    </p>
    <BaseButton
      v-if="uncertain"
      :label="t('Refresh')"
      icon="refresh"
      type="primary-text"
      @click="load"
    />
    <form
      v-if="fields"
      class="flex max-w-2xl flex-col gap-6 rounded-lg border border-gray-20 p-6"
      @submit.prevent="save"
    >
      <BaseInputText
        id="session-category-title"
        v-model="fields.title"
        name="title"
        :label="t('Category name')"
        maxlength="50"
        required
        :disabled="saving || uncertain"
      />
      <Message
        severity="info"
        :closable="false"
        >{{
          t("The time limit of a category is referential, will not affect the boundaries of a training session")
        }}</Message
      >
      <div class="grid gap-4 sm:grid-cols-2">
        <BaseCalendar
          id="session-category-start"
          v-model="startDate"
          :label="`${t('Start date')} *`"
          :is-invalid="Boolean(dateErrors.start)"
          :error-text="dateErrors.start"
          :disabled="saving || uncertain"
        />
        <div class="flex items-start gap-2">
          <div class="min-w-0 flex-1">
            <BaseCalendar
              id="session-category-end"
              v-model="endDate"
              :label="t('End date')"
              :is-invalid="Boolean(dateErrors.end)"
              :error-text="dateErrors.end"
              :disabled="saving || uncertain"
            />
          </div>
          <BaseButton
            id="session-category-clear-end"
            :label="`${t('Clear')}: ${t('End date')}`"
            icon="close"
            type="tertiary-alternative"
            only-icon
            :disabled="saving || uncertain || !fields.date_end"
            @click="endDate = null"
          />
        </div>
      </div>
      <LayoutFormButtons>
        <BaseButton
          :label="t('Cancel')"
          icon="close"
          type="tertiary-alternative"
          :disabled="saving"
          @click="navigate"
        />
        <BaseButton
          id="session-category-save"
          :label="t('Save')"
          icon="save"
          type="success"
          is-submit
          :disabled="saving || uncertain || datesInvalid"
          :is-loading="saving"
        />
      </LayoutFormButtons>
    </form>
  </div>
</template>
