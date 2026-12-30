<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="t('Export all test results')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        :route="{ name: 'AdminSessionsSection' }"
        icon="back"
        type="tertiary-alternative-text"
        only-icon
        size="small"
      />
    </SectionHeader>
    <form
      class="flex w-full max-w-4xl flex-col gap-4"
      @submit.prevent="download"
    >
      <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
        <BaseSelect
          id="session_id"
          v-model="sessionId"
          name="session_id"
          :label="t('Session')"
          :options="sessionOptions"
          :disabled="initialLoading || downloading"
          filter
          @change="changeSession"
        />
        <BaseSelect
          id="selected_course"
          v-model="courseId"
          name="selected_course"
          :label="t('Course')"
          :options="courses"
          :disabled="initialLoading || loadingCourses || downloading"
          :is-loading="loadingCourses"
          :show-required-marker="true"
          filter
          @change="changeCourse"
        />
      </div>
      <BaseSelect
        id="exerciseId"
        v-model="exerciseId"
        name="exerciseId"
        :label="t('Test')"
        :options="exercises"
        :disabled="initialLoading || loadingExercises || !courseId || downloading"
        :is-loading="loadingExercises"
        :show-required-marker="true"
        filter
      />
      <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
        <div class="flex items-start gap-2">
          <div class="min-w-0 flex-1">
            <BaseCalendar
              id="start_date"
              v-model="startDate"
              show-time
              :label="`${t('Start date')} (UTC)`"
              :disabled="downloading"
            />
          </div>
          <BaseButton
            type="tertiary-alternative"
            icon="close"
            :label="`${t('Clear')}: ${t('Start date')}`"
            :disabled="downloading || !startDate"
            only-icon
            @click="((startDate = null), (error = ''))"
          />
        </div>
        <div class="flex items-start gap-2">
          <div class="min-w-0 flex-1">
            <BaseCalendar
              id="end_date"
              v-model="endDate"
              show-time
              :label="`${t('End date')} (UTC)`"
              :disabled="downloading"
            />
          </div>
          <BaseButton
            type="tertiary-alternative"
            icon="close"
            :label="`${t('Clear')}: ${t('End date')}`"
            :disabled="downloading || !endDate"
            only-icon
            @click="((endDate = null), (error = ''))"
          />
        </div>
      </div>
      <Message
        v-if="error"
        severity="error"
        :closable="false"
        >{{ error }}</Message
      >
      <Message
        v-if="downloading"
        severity="info"
        :closable="false"
      >
        {{ t("Generating file, do not close this tab") }}
      </Message>
      <div class="flex flex-wrap justify-end gap-2">
        <BaseButton
          type="tertiary-alternative"
          icon="close"
          :label="t('Reset dates')"
          :disabled="downloading || (!startDate && !endDate)"
          @click="resetDates"
        />
        <BaseButton
          type="primary"
          icon="download"
          :label="t('Export')"
          :disabled="!canDownload"
          :is-loading="downloading"
          is-submit
        />
      </div>
    </form>
  </div>
</template>

<script setup>
import { computed, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import Message from "primevue/message"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseCalendar from "../../components/basecomponents/BaseCalendar.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import baseService from "../../services/baseService"

const { t } = useI18n()
const route = useRoute()
const endpoint = "/admin/exercise-results-export-data"
const config = { skipCourseContext: true }
const sessions = ref([])
const courses = ref([])
const exercises = ref([])
const sessionId = ref(0)
const courseId = ref(null)
const exerciseId = ref(null)
const startDate = ref(null)
const endDate = ref(null)
const initialLoading = ref(true)
const loadingCourses = ref(false)
const loadingExercises = ref(false)
const downloading = ref(false)
const error = ref("")
let courseRequest = 0
let exerciseRequest = 0

const sessionOptions = computed(() => [{ value: 0, label: t("Base course") }, ...sessions.value])
const canDownload = computed(
  () =>
    !initialLoading.value &&
    !loadingCourses.value &&
    !loadingExercises.value &&
    !downloading.value &&
    !!courseId.value &&
    !!exerciseId.value,
)

async function changeSession() {
  const revision = ++courseRequest
  ++exerciseRequest
  courseId.value = null
  exerciseId.value = null
  courses.value = []
  exercises.value = []
  loadingCourses.value = true
  loadingExercises.value = false
  error.value = ""
  try {
    const data = await baseService.get(`${endpoint}/courses`, { sessionId: sessionId.value }, config)
    if (revision === courseRequest) courses.value = data.items
  } catch {
    if (revision === courseRequest) error.value = t("Error")
  } finally {
    if (revision === courseRequest) loadingCourses.value = false
  }
}

async function changeCourse() {
  const revision = ++exerciseRequest
  exerciseId.value = null
  exercises.value = []
  error.value = ""
  if (!courseId.value) {
    loadingExercises.value = false
    return
  }
  loadingExercises.value = true
  try {
    const data = await baseService.get(
      `${endpoint}/exercises`,
      { sessionId: sessionId.value, courseId: courseId.value },
      config,
    )
    if (revision === exerciseRequest) exercises.value = data.items
  } catch {
    if (revision === exerciseRequest) error.value = t("Error")
  } finally {
    if (revision === exerciseRequest) loadingExercises.value = false
  }
}

function readId(value) {
  return typeof value === "string" && /^\d+$/.test(value) ? Number(value) : 0
}

onMounted(async () => {
  try {
    const data = await baseService.get(`${endpoint}/sessions`, {}, config)
    sessions.value = data.items
    const requestedSession = readId(route.query.session_id)
    if (requestedSession && !sessions.value.some((item) => item.value === requestedSession)) {
      error.value = t("Not allowed")
      return
    }
    sessionId.value = requestedSession
    await changeSession()
    const requestedCourse = readId(route.query.selected_course)
    if (requestedCourse && courses.value.some((item) => item.value === requestedCourse)) {
      courseId.value = requestedCourse
      await changeCourse()
      const requestedExercise = readId(route.query.exerciseId)
      if (exercises.value.some((item) => item.value === requestedExercise)) exerciseId.value = requestedExercise
    }
  } catch {
    error.value = t("Not allowed")
  } finally {
    initialLoading.value = false
  }
})

function resetDates() {
  startDate.value = null
  endDate.value = null
}

function formatUtcDate(value, endOfMinute = false) {
  if (!value) return null

  // The selected wall-clock time represents UTC.
  const pad = (number) => String(number).padStart(2, "0")
  const date = `${value.getFullYear()}-${pad(value.getMonth() + 1)}-${pad(value.getDate())}`
  const time = `${pad(value.getHours())}:${pad(value.getMinutes())}`

  return `${date}T${time}:${endOfMinute ? "59" : "00"}`
}

async function download() {
  if (!canDownload.value) return
  error.value = ""
  if (startDate.value && endDate.value && formatUtcDate(startDate.value) > formatUtcDate(endDate.value, true)) {
    error.value = t("Start date must be before the end date")
    return
  }
  downloading.value = true
  try {
    const response = await baseService.postRaw(
      `${endpoint}/download`,
      {
        sessionId: sessionId.value,
        courseId: courseId.value,
        exerciseId: exerciseId.value,
        startDate: formatUtcDate(startDate.value),
        endDate: formatUtcDate(endDate.value, true),
      },
      { ...config, responseType: "blob", timeout: 0 },
    )
    if (!response.headers["content-type"]?.includes("application/zip")) throw new Error("Unexpected download response")
    const url = URL.createObjectURL(response.data)
    const link = document.createElement("a")
    link.href = url
    link.download = `pdfexport-S${sessionId.value}-C${courseId.value}-T${exerciseId.value}.zip`
    document.body.appendChild(link)
    link.click()
    link.remove()
    setTimeout(() => URL.revokeObjectURL(url), 1000)
  } catch (e) {
    const data = e.response?.data
    let key = e.response?.status === 403 ? "Not allowed" : "Error"
    if (data instanceof Blob) {
      try {
        const body = JSON.parse(await data.text())
        if (
          [
            "No result found for export in this test.",
            "Start date must be before the end date",
            "Too many attempts. Narrow the date range.",
            "Invalid date",
          ].includes(body.error)
        )
          key = body.error
      } catch {
        // Do not display server exception details.
      }
    }
    error.value = t(key)
  } finally {
    downloading.value = false
  }
}
</script>
