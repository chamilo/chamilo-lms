<script setup>
import { computed, onMounted, ref, watch } from "vue"
import { onBeforeRouteLeave, useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import Message from "primevue/message"
import Column from "primevue/column"
import BaseAutocomplete from "../../components/basecomponents/BaseAutocomplete.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseInputNumber from "../../components/basecomponents/BaseInputNumber.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { requireConfirmation } = useConfirmation()
const endpoint = "/admin/session-results-move-data"
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const searchCourse = ref(null)
const manualId = ref(0)
const course = ref(null)
const sessions = ref([])
const source = ref(0)
const destination = ref(null)
const preview = ref(null)
const moved = ref(null)
const confirmed = ref(false)
const loading = ref(false)
const busy = ref(false)
const error = ref("")
const types = {
  exercises: "Tests",
  qualifications: "Exercise corrections",
  confirmations: "Exercise confirmations",
  courseAccess: "Course access",
  lastAccess: "Last access",
  learningPaths: "Learning paths",
  agenda: "Agenda",
  assignments: "Assignments",
  dropbox: "Dropbox",
  dropboxPosts: "Dropbox recipients",
}
const locked = computed(() => busy.value || loading.value)
const sourceOptions = computed(() => [
  { value: 0, label: t("Base course") },
  ...sessions.value.map(({ id, title }) => ({ value: id, label: title })),
])
const destinationOptions = computed(() =>
  sessions.value.filter(({ id }) => id !== source.value).map(({ id, title }) => ({ value: id, label: title })),
)
const ready = computed(() => Boolean(course.value && destination.value && source.value !== destination.value))
const canMove = computed(() => ready.value && preview.value?.canMove && confirmed.value && !locked.value)
const selectedCourseId = computed(() => manualId.value || searchCourse.value?.id || 0)
const resultById = computed(() => new Map((moved.value?.moved || []).map((item) => [item.id, item])))
function report(exception) {
  error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
}
function invalidate() {
  preview.value = null
  moved.value = null
  confirmed.value = false
  error.value = ""
}
watch([source, destination], invalidate)
watch(source, (id) => {
  if (id === destination.value) destination.value = null
})
watch([searchCourse, manualId], () => {
  course.value = null
  sessions.value = []
  destination.value = null
  source.value = 0
  invalidate()
})
async function findCourses(query) {
  const data = await baseService.get(`${endpoint}/courses`, { ...context, q: query }, config)
  return data.items
}
async function loadSessions(preset = false) {
  if (!Number.isInteger(selectedCourseId.value) || selectedCourseId.value <= 0 || locked.value) return
  const id = selectedCourseId.value
  invalidate()
  loading.value = true
  try {
    const data = await baseService.get(`${endpoint}/sessions/${id}`, context, config)
    course.value = data.course
    sessions.value = data.sessions
    source.value = 0
    destination.value = null
    if (preset) {
      const from = Number(route.query.source_session_id || 0)
      const to = Number(route.query.destination_session_id || 0)
      if (sessions.value.some(({ id }) => id === from)) source.value = from
      if (to !== source.value && sessions.value.some(({ id }) => id === to)) destination.value = to
    }
  } catch (exception) {
    course.value = null
    sessions.value = []
    report(exception)
  } finally {
    loading.value = false
  }
}
function payload() {
  return { courseId: course.value.id, sourceSessionId: source.value, destinationSessionId: destination.value }
}
async function compare() {
  if (!ready.value || locked.value) return
  invalidate()
  loading.value = true
  try {
    preview.value = await baseService.post(`${endpoint}/compare`, payload(), {}, { ...config, params: context })
  } catch (exception) {
    report(exception)
  } finally {
    loading.value = false
  }
}
function confirmMove() {
  if (!canMove.value) return
  const data = { ...payload(), revision: preview.value.revision, confirmed: true }
  requireConfirmation({
    message: t(
      "Move the selected learners' results permanently? The source results will no longer be in their original context.",
    ),
    accept: () => {
      if (
        canMove.value &&
        preview.value.revision === data.revision &&
        JSON.stringify(payload()) ===
          JSON.stringify({
            courseId: data.courseId,
            sourceSessionId: data.sourceSessionId,
            destinationSessionId: data.destinationSessionId,
          })
      )
        execute(data)
    },
  })
}
async function execute(data) {
  busy.value = true
  error.value = ""
  confirmed.value = false
  try {
    const result = await baseService.post(`${endpoint}/execute`, data, {}, { ...config, params: context })
    moved.value = result
    preview.value = { ...preview.value, canMove: false }
  } catch (exception) {
    if (preview.value) preview.value = { ...preview.value, canMove: false }
    report(exception)
  } finally {
    busy.value = false
  }
}
function totals(learner) {
  return Object.entries(types)
    .map(([key, label]) => ({
      key,
      label: t(label),
      source: learner.source.counts[key],
      destination: learner.destination.counts[key],
      moved: resultById.value.get(learner.id)?.counts[key] ?? 0,
    }))
    .filter((item) => item.source || item.destination || item.moved)
}
onBeforeRouteLeave(() => !busy.value)
onMounted(async () => {
  const id = Number(route.query.course_id)
  if (Number.isSafeInteger(id) && id > 0) {
    manualId.value = id
    // Let the selection watcher clear old state before loading a preset.
    await Promise.resolve()
    await loadSessions(true)
  }
})
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="t('Move users results from base course to a session')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        type="tertiary-alternative-text"
        only-icon
        :disabled="locked"
        @click="router.push({ name: 'AdminSessionsSection' })"
        size="small"
      />
    </SectionHeader>
    <Message
      severity="info"
      :closable="false"
      >{{
        t(
          "Move tracking data from the base course or a source session to another session. Use comparison first to review the affected learner data.",
        )
      }}</Message
    >
    <Message
      v-if="error"
      severity="error"
      :closable="false"
      >{{ error }}</Message
    >
    <Message
      v-if="moved"
      severity="success"
      :closable="false"
      >{{ t("The move process has finished") }}</Message
    >
    <section class="flex flex-col gap-4 rounded-lg border border-gray-25 p-4">
      <div class="grid gap-4 md:grid-cols-2">
        <BaseAutocomplete
          id="course_id"
          v-model="searchCourse"
          :label="t('Course')"
          option-label="label"
          :search="findCourses"
          :disabled="locked || manualId > 0"
        />
        <BaseInputNumber
          id="course_id_manual"
          v-model="manualId"
          :label="t('Course ID')"
          :min="0"
          :disabled="locked"
        />
      </div>
      <p class="text-sm">{{ t("Search for a course or use the manual course ID field below.") }}</p>
      <div class="flex justify-end">
        <BaseButton
          :label="t('Load sessions')"
          :disabled="locked || !selectedCourseId"
          :is-loading="loading"
          @click="loadSessions()"
        />
      </div>
      <template v-if="course">
        <p class="font-semibold">{{ t("Selected course") }}: {{ course.label }} #{{ course.id }}</p>
        <Message
          v-if="!sessions.length"
          severity="warn"
          :closable="false"
          >{{ t("No sessions found for this course") }}</Message
        >
        <template v-else>
          <div class="grid gap-4 md:grid-cols-2">
            <BaseSelect
              id="source_session_id"
              v-model="source"
              name="source_session_id"
              :label="t('Source')"
              :options="sourceOptions"
              :disabled="locked"
              filter
            />
            <BaseSelect
              id="destination_session_id"
              v-model="destination"
              name="destination_session_id"
              :label="t('Destination')"
              :options="destinationOptions"
              :disabled="locked"
              filter
            />
          </div>
          <Message
            severity="warn"
            :closable="false"
            >{{
              t(
                "Back up the affected data and stop learner activity in both contexts before moving results. Existing enrollments in the source are retained.",
              )
            }}</Message
          >
          <p class="text-sm">{{ t("Forums, surveys and gradebook results are not relocated by this tool.") }}</p>
          <div class="flex flex-wrap justify-end gap-2">
            <BaseButton
              type="secondary"
              :label="t('Compare stats')"
              :disabled="locked || !ready"
              @click="compare"
            />
          </div>
        </template>
      </template>
    </section>
    <section
      v-if="preview"
      class="flex flex-col gap-4"
    >
      <h2 class="text-xl font-semibold">{{ t("Results") }}</h2>
      <Message
        v-if="!preview.learners.length"
        severity="warn"
        :closable="false"
        >{{ t("No learners found") }}</Message
      >
      <Message
        v-else-if="!moved && !preview.canMove"
        severity="warn"
        :closable="false"
        >{{ t("Resolve all listed conflicts before moving results. No data has been moved.") }}</Message
      >
      <Message
        v-else-if="!moved"
        severity="info"
        :closable="false"
        >{{ t("Comparison finished. No data has been moved.") }}</Message
      >
      <p
        v-if="moved"
        class="text-sm"
      >
        {{ t("The comparison below shows the data before the move. Compare again to verify the new state.") }}
      </p>
      <BaseCheckbox
        v-if="preview.canMove && !moved"
        id="confirm_move"
        v-model="confirmed"
        name="confirm_move"
        :label="t('I have a backup and learners are not using the affected contexts.')"
        :disabled="locked"
      />
      <details
        v-for="learner in preview.learners"
        :key="learner.id"
        class="rounded-lg border border-gray-25 p-4"
        :open="preview.learners.length === 1 || learner.blockers.length > 0"
      >
        <summary class="cursor-pointer font-semibold">
          {{ learner.name }} #{{ learner.id }} —
          {{
            t(
              moved?.enrolled?.includes(learner.id)
                ? "Subscribed"
                : learner.subscribed
                  ? "Already subscribed"
                  : "Will be subscribed",
            )
          }}
        </summary>
        <div class="mt-4 flex flex-col gap-4">
          <Message
            v-for="blocker in learner.blockers"
            :key="blocker"
            severity="warn"
            :closable="false"
            >{{ t(blocker) }}</Message
          >
          <BaseTable
            :values="totals(learner)"
            data-key="key"
            :rows="10"
            :text-for-empty="t('No results found')"
          >
            <Column
              field="label"
              :header="t('Type')"
            />
            <Column
              field="source"
              :header="t('Source')"
            />
            <Column
              field="destination"
              :header="t('Destination')"
            />
            <Column
              v-if="moved"
              field="moved"
              :header="t('Moved records')"
            />
          </BaseTable>
          <div class="grid gap-4 md:grid-cols-2">
            <section
              v-for="side in ['source', 'destination']"
              :key="side"
              class="flex flex-col gap-2 rounded-lg border border-gray-25 p-3"
            >
              <h3 class="font-semibold">{{ t(side === "source" ? "Source" : "Destination") }}</h3>
              <div
                v-for="attempt in learner[side].exercises"
                :key="attempt.id"
                class="text-sm"
              >
                {{ t("Attempt") }} #{{ attempt.id }} — {{ t("Test") }} #{{ attempt.quizId
                }}<span v-if="attempt.lpId"> — {{ t("Learning path") }} #{{ attempt.lpId }}</span
                ><br />
                {{ t("Date") }}: {{ attempt.date }} — {{ t("Score") }}: {{ attempt.score }} / {{ attempt.maxScore }}
              </div>
              <div
                v-for="lp in learner[side].learningPaths"
                :key="lp.id"
                class="text-sm"
              >
                {{ t("Learning path") }} #{{ lp.id }} — {{ t("Progress") }}: {{ lp.progress }}% — {{ t("Score") }}:
                {{ lp.score ?? "-" }}
              </div>
              <div
                v-for="kind in ['agenda', 'assignments']"
                :key="kind"
              >
                <p
                  v-for="item in learner[side][kind]"
                  :key="item.id"
                  class="text-sm"
                >
                  {{ t(types[kind]) }} #{{ item.id }} — {{ item.title }}
                </p>
              </div>
            </section>
          </div>
        </div>
      </details>
      <div
        v-if="!moved"
        class="flex justify-end"
      >
        <BaseButton
          type="danger"
          :label="t('Move')"
          :disabled="!canMove"
          :is-loading="busy"
          @click="confirmMove"
        />
      </div>
    </section>
  </div>
</template>
