<script setup>
import { computed, onMounted, ref, watch } from "vue"
import { onBeforeRouteLeave, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseRadioButtons from "../../components/basecomponents/BaseRadioButtons.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import ResourceSelector from "../../components/coursemaintenance/ResourceSelector.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const { t } = useI18n()
const router = useRouter()
const { requireConfirmation } = useConfirmation()
const endpoint = "/admin/session-course-copy-data"
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const sessions = ref([])
const originSession = ref(null)
const originCourse = ref(null)
const destinationSession = ref(null)
const destinationCourse = ref(null)
const originCourses = ref([])
const destinationCourses = ref([])
const loadingOrigin = ref(false)
const loadingDestination = ref(false)
const loading = ref(false)
const busy = ref(false)
const onlySession = ref(false)
const mode = ref("full_copy")
const copyOptions = computed(() => [
  { value: "full_copy", label: t("Full copy") },
  { value: "select_items", label: t("Select resources") },
])
const preview = ref(null)
const resources = ref({})
const replaceGradebook = ref(false)
const error = ref("")
const success = ref(false)
const uncertain = ref(false)
const failedTools = ref([])
let originSequence = 0
let destinationSequence = 0

const sessionOptions = computed(() => sessions.value.map(({ id, title }) => ({ value: id, label: title })))
const destinationOptions = computed(() =>
  sessions.value
    .filter(({ id, canReceive }) => id !== originSession.value && canReceive)
    .map(({ id, title }) => ({ value: id, label: title })),
)
const ready = computed(() =>
  Boolean(originSession.value && originCourse.value && destinationSession.value && destinationCourse.value),
)
const locked = computed(() => loading.value || busy.value || uncertain.value || success.value)
const hasSelection = computed(() => Object.values(resources.value).some((items) => Object.values(items).some(Boolean)))
const needsGradebookConfirmation = computed(() =>
  Boolean(
    preview.value?.hasDestinationGradebook &&
    (mode.value === "full_copy"
      ? preview.value.tree.some(({ type }) => type === "gradebook")
      : Object.values(resources.value.gradebook || {}).some(Boolean)),
  ),
)
const canCopy = computed(
  () =>
    ready.value &&
    preview.value &&
    !locked.value &&
    (mode.value === "full_copy" || hasSelection.value) &&
    (!needsGradebookConfirmation.value || replaceGradebook.value),
)

function report(exception) {
  error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
}
function invalidatePreview() {
  preview.value = null
  resources.value = {}
  replaceGradebook.value = false
  error.value = ""
}
async function loadCourses(id, source) {
  const sequence = source ? ++originSequence : ++destinationSequence
  const list = source ? originCourses : destinationCourses
  const pending = source ? loadingOrigin : loadingDestination
  const current = () => sequence === (source ? originSequence : destinationSequence)
  list.value = []
  pending.value = Boolean(id)
  if (!id) return
  try {
    const data = await baseService.get(`${endpoint}/courses/${id}`, context, config)
    if (current()) list.value = data.courses.map(({ id, title, code }) => ({ value: id, label: `${title} (${code})` }))
  } catch (exception) {
    if (current()) report(exception)
  } finally {
    if (current()) pending.value = false
  }
}
watch(originSession, (id) => {
  originCourse.value = null
  if (destinationSession.value === id) destinationSession.value = null
  loadCourses(id, true)
})
watch(destinationSession, (id) => {
  destinationCourse.value = null
  loadCourses(id, false)
})
watch([originSession, originCourse, destinationSession, destinationCourse, mode, onlySession], invalidatePreview)
watch(
  resources,
  () => {
    replaceGradebook.value = false
  },
  { deep: true },
)

function payload() {
  return {
    originSessionId: originSession.value,
    originCourseId: originCourse.value,
    destinationSessionId: destinationSession.value,
    destinationCourseId: destinationCourse.value,
    onlySession: onlySession.value,
    mode: mode.value,
    resources: mode.value === "select_items" ? resources.value : {},
    replaceGradebook: replaceGradebook.value,
  }
}
async function review() {
  if (!ready.value || locked.value) return
  invalidatePreview()
  loading.value = true
  try {
    preview.value = await baseService.post(`${endpoint}/preview`, payload(), {}, { ...config, params: context })
  } catch (exception) {
    report(exception)
  } finally {
    loading.value = false
  }
}
function confirmCopy() {
  if (!canCopy.value) return
  const data = JSON.stringify(payload())
  requireConfirmation({
    message: t(
      "Copy resources to the selected destination? Copying is not reversible and duplicate resources may be renamed.",
    ),
    accept: () => {
      if (canCopy.value && data === JSON.stringify(payload())) execute(JSON.parse(data))
    },
  })
}
async function execute(data) {
  busy.value = true
  error.value = ""
  try {
    const result = await baseService.post(`${endpoint}/execute`, data, {}, { ...config, params: context })
    if (result.ok !== true) {
      uncertain.value = true
      error.value = t("Copy may be incomplete. Check the destination before retrying.")
      return
    }
    success.value = true
  } catch (exception) {
    const response = exception?.response
    uncertain.value =
      !response || response.data?.partial === true || (response.status >= 500 && response.data?.partial !== false)
    failedTools.value = Array.isArray(response?.data?.failedTools) ? response.data.failedTools : []
    if (uncertain.value) error.value = t("Copy may be incomplete. Check the destination before retrying.")
    else report(exception)
  } finally {
    busy.value = false
  }
}
function reset() {
  if (busy.value || loading.value) return
  originSession.value = null
  destinationSession.value = null
  originCourse.value = null
  destinationCourse.value = null
  success.value = false
  uncertain.value = false
  failedTools.value = []
  invalidatePreview()
}
onBeforeRouteLeave(() => !busy.value)
onMounted(async () => {
  loading.value = true
  try {
    const data = await baseService.get(endpoint, context, config)
    sessions.value = data.sessions
  } catch (exception) {
    report(exception)
  } finally {
    loading.value = false
  }
})
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="t('Copy from course in session to another session')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        type="tertiary-alternative-text"
        only-icon
        size="small"
        :disabled="busy"
        @click="router.push({ name: 'AdminSessionList' })"
      />
    </SectionHeader>
    <Message
      v-if="error"
      severity="error"
      :closable="false"
      >{{ error }}</Message
    >
    <Message
      v-if="success"
      severity="success"
      :closable="false"
      >{{ t("Copy operation finished. Check the destination.") }}</Message
    >
    <p
      v-if="failedTools.length"
      class="text-sm"
    >
      {{ t("Failed tools") }}: {{ failedTools.join(", ") }}
    </p>
    <Message
      severity="info"
      :closable="false"
      >{{
        t("Copy course resources between two different sessions. Student results and enrollments are not copied.")
      }}</Message
    >
    <div class="grid gap-4 md:grid-cols-2">
      <section class="flex flex-col gap-4 rounded-lg border border-gray-25 p-4">
        <h2 class="font-semibold">{{ t("Source") }}</h2>
        <BaseSelect
          id="origin_session"
          v-model="originSession"
          name="origin_session"
          :label="t('Session')"
          :options="sessionOptions"
          filter
          :disabled="locked"
        />
        <BaseSelect
          id="origin_course"
          v-model="originCourse"
          name="origin_course"
          :label="t('Course')"
          :options="originCourses"
          filter
          :is-loading="loadingOrigin"
          :disabled="locked || !originSession || loadingOrigin"
        />
      </section>
      <section class="flex flex-col gap-4 rounded-lg border border-gray-25 p-4">
        <h2 class="font-semibold">{{ t("Destination") }}</h2>
        <BaseSelect
          id="destination_session"
          v-model="destinationSession"
          name="destination_session"
          :label="t('Session')"
          :options="destinationOptions"
          filter
          :disabled="locked"
        />
        <BaseSelect
          id="destination_course"
          v-model="destinationCourse"
          name="destination_course"
          :label="t('Course')"
          :options="destinationCourses"
          filter
          :is-loading="loadingDestination"
          :disabled="locked || !destinationSession || loadingDestination"
        />
      </section>
    </div>
    <section class="flex flex-col gap-4 rounded-lg border border-gray-25 p-4">
      <BaseCheckbox
        id="copy_only_session_items"
        v-model="onlySession"
        name="copy_only_session_items"
        :label="t('Copy only session items')"
        :disabled="locked"
      />
      <p class="text-sm">{{ t("When disabled, base course resources are included.") }}</p>
      <fieldset
        :disabled="locked"
        :inert="locked"
      >
        <BaseRadioButtons
          v-model="mode"
          name="copy_type"
          :title="t('Copy type')"
          :options="copyOptions"
        />
      </fieldset>
      <div class="flex justify-end">
        <BaseButton
          :label="t('Review resources')"
          type="primary"
          :disabled="!ready || locked || loadingOrigin || loadingDestination"
          @click="review"
        />
      </div>
    </section>
    <p
      v-if="loading || busy"
      role="status"
    >
      {{ t("Please wait") }}
    </p>
    <section
      v-if="preview"
      class="flex flex-col gap-4 rounded-lg border border-gray-25 p-4"
    >
      <template v-if="mode === 'select_items' && !locked">
        <ResourceSelector
          v-model="resources"
          :groups="preview.tree"
          :title="t('Select resources')"
          :empty-text="t('No resources available.')"
        />
        <Message
          severity="info"
          :closable="false"
          >{{
            t("Select linked resources together, including resources used by assessments and learning paths.")
          }}</Message
        >
      </template>
      <template v-else-if="mode === 'full_copy'">
        <h2 class="font-semibold">{{ t("Resources to copy") }}</h2>
        <ul class="list-disc ps-5">
          <li
            v-for="group in preview.tree"
            :key="group.type"
          >
            {{ t(group.title) }}
          </li>
        </ul>
      </template>
      <Message
        v-if="!preview.tree.length"
        severity="warn"
        :closable="false"
        >{{ t("Source course has no resources.") }}</Message
      >
      <template v-if="needsGradebookConfirmation">
        <Message
          severity="warn"
          :closable="false"
          >{{
            t("Copying assessments replaces existing destination gradebook categories and may remove their results.")
          }}</Message
        >
        <BaseCheckbox
          id="replace_gradebook"
          v-model="replaceGradebook"
          name="replace_gradebook"
          :label="t('Allow replacing destination assessments and their existing results')"
          :disabled="locked"
        />
      </template>
      <div class="flex justify-end gap-2">
        <BaseButton
          v-if="success || uncertain"
          :label="t('Start a new copy')"
          type="secondary"
          @click="reset"
        />
        <BaseButton
          v-else
          :label="t('Copy course')"
          type="primary"
          :disabled="!canCopy || !preview.tree.length"
          @click="confirmCopy"
        />
      </div>
    </section>
  </div>
</template>
