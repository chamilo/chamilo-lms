<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import { useConfirmation } from "../../composables/useConfirmation"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import LayoutFormButtons from "../../components/layout/LayoutFormButtons.vue"
import Message from "primevue/message"
import SessionEnrollmentCopy from "./SessionEnrollmentCopy.vue"
import baseService from "../../services/baseService"

const props = defineProps({ kind: { type: String, required: true } })
const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const route = useRoute()
const router = useRouter()
const sessionId = computed(() => {
  const id = route.query.id_session
  return typeof id === "string" && /^\d+$/.test(id) && Number.isSafeInteger(Number(id)) ? Number(id) : 0
})
const wizard = computed(() => ["1", "true"].includes(route.query.add))
const isCourses = computed(() => props.kind === "courses")
const enrollmentMethod = computed(() =>
  !isCourses.value && ["classes", "teachers", "students"].includes(route.query.method) ? route.query.method : "users",
)
const isCopy = computed(() => ["teachers", "students"].includes(enrollmentMethod.value))
const activeKind = computed(() => (isCourses.value ? "courses" : isCopy.value ? "users" : enrollmentMethod.value))
const isClasses = computed(() => activeKind.value === "classes")
const title = computed(() => t(isCourses.value ? "Add courses to this session" : "Subscribe users to this session"))
const overviewUrl = computed(() => `/admin/session-overview?id_session=${sessionId.value}`)
const returnUrl = computed(() =>
  isCourses.value && !wizard.value && route.query.from === "course-list"
    ? `/admin/session-course-list?id_session=${sessionId.value}`
    : overviewUrl.value,
)
const coursesUrl = computed(() => `/admin/session-add-courses?id_session=${sessionId.value}&add=1`)
const usersUrl = computed(() => `/admin/session-add-users?id_session=${sessionId.value}&add=1`)
const endpoint = computed(() => `/admin/session-enrollment-data/${sessionId.value}/${activeKind.value}`)
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const data = ref(null)
const sessionMeta = ref(null)
const visitedCopy = ref({ teachers: false, students: false })
const teacherCopy = ref(null)
const studentCopy = ref(null)
const query = ref("")
const appliedQuery = ref("")
const page = ref(1)
const selections = ref({ courses: new Map(), users: new Map(), classes: new Map() })
const selected = computed(() => selections.value[activeKind.value])
const chosen = computed(() => [...selected.value.values()])
const loading = ref(false)
const saving = ref(false)
const uncertain = ref(false)
const error = ref("")
const copyEvaluation = ref(false)
const copyTeachers = ref(false)
const importAssignments = ref(false)
let requestSequence = 0
const anyBusy = computed(() => saving.value || teacherCopy.value?.busy || studentCopy.value?.busy)
const anyUncertain = computed(() => uncertain.value || teacherCopy.value?.uncertain || studentCopy.value?.uncertain)
const hasUnsaved = computed(
  () =>
    Object.values(selections.value).some((items) => items.size) ||
    teacherCopy.value?.dirty ||
    studentCopy.value?.dirty ||
    copyEvaluation.value ||
    copyTeachers.value ||
    importAssignments.value,
)

function toggle(item, checked) {
  if (checked && selected.value.size >= 200) return
  if (checked) selected.value.set(item.id, item)
  else selected.value.delete(item.id)
}

function remove(item) {
  selected.value.delete(item.id)
}

function clearSelection() {
  selected.value.clear()
}

function showError(exception) {
  error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
}

async function load(targetPage = 1) {
  if (!sessionId.value) {
    error.value = t("Invalid selection.")
    return
  }
  const sequence = ++requestSequence
  loading.value = true
  error.value = ""
  try {
    const response = await baseService.get(
      endpoint.value,
      { ...context, q: appliedQuery.value, page: targetPage },
      config,
    )
    if (sequence !== requestSequence) return
    if (!Array.isArray(response.items)) throw new Error("Invalid session enrollment response")
    data.value = response
    sessionMeta.value = response
    page.value = targetPage
  } catch (exception) {
    if (sequence !== requestSequence) return
    data.value = null
    showError(exception)
  } finally {
    if (sequence === requestSequence) loading.value = false
  }
}

function search() {
  appliedQuery.value = query.value.trim()
  return load(1)
}

function previous() {
  return load(page.value - 1)
}

function next() {
  return load(page.value + 1)
}

function switchMethod(method) {
  if (anyBusy.value || anyUncertain.value || method === enrollmentMethod.value) return
  router.replace({ query: { ...route.query, method } })
}

function navigate(destination) {
  if (anyBusy.value) return
  if (hasUnsaved.value) {
    requireConfirmation({
      message: t("Discard unsaved selections?"),
      accept: () => window.location.assign(destination),
    })
    return
  }
  window.location.assign(destination)
}

function goBack() {
  if (!sessionMeta.value) {
    navigate("/admin/session-list")
    return
  }
  navigate(!isCourses.value && wizard.value ? coursesUrl.value : returnUrl.value)
}

function finish() {
  navigate(isCourses.value && wizard.value ? usersUrl.value : returnUrl.value)
}

async function submit() {
  if (!data.value || anyBusy.value || loading.value || anyUncertain.value || data.value.readOnly || isCopy.value) return
  if (!chosen.value.length) {
    if (wizard.value && !isClasses.value) finish()
    return
  }
  const targetSession = sessionId.value
  const targetKind = activeKind.value
  saving.value = true
  error.value = ""
  let completed = false
  try {
    await baseService.post(
      endpoint.value,
      {
        ids: [...selected.value.keys()],
        copyEvaluation: copyEvaluation.value,
        copyTeachers: copyTeachers.value,
        importAssignments: importAssignments.value,
      },
      {},
      { ...config, params: context },
    )
    if (targetSession !== sessionId.value || targetKind !== activeKind.value) return
    clearSelection()
    copyEvaluation.value = false
    copyTeachers.value = false
    importAssignments.value = false
    if (isClasses.value) {
      await router.replace({ query: { ...route.query, method: "users" } })
    } else {
      await load()
      completed = true
    }
  } catch (exception) {
    if (targetSession !== sessionId.value || targetKind !== activeKind.value) return
    uncertain.value =
      !exception?.response || exception.response.status >= 500 || Boolean(exception.response.data?.uncertain)
    showError(exception)
  } finally {
    saving.value = false
  }
  if (completed) finish()
}

function refreshOnFocus() {
  if (!isCopy.value && !loading.value && !anyBusy.value && !anyUncertain.value && data.value) load(page.value)
}

onMounted(() => window.addEventListener("focus", refreshOnFocus))
onUnmounted(() => window.removeEventListener("focus", refreshOnFocus))

watch(
  [sessionId, () => props.kind, enrollmentMethod],
  ([id, kind, method], previous) => {
    const newContext = !previous?.length || id !== previous[0] || kind !== previous[1]
    error.value = ""
    query.value = ""
    appliedQuery.value = ""
    page.value = 1
    requestSequence++
    loading.value = false
    if (newContext) {
      data.value = null
      sessionMeta.value = null
      visitedCopy.value = { teachers: false, students: false }
      selections.value = { courses: new Map(), users: new Map(), classes: new Map() }
      copyEvaluation.value = false
      copyTeachers.value = false
      importAssignments.value = false
      uncertain.value = false
    }
    if (isCopy.value) {
      visitedCopy.value[method] = true
      if (!sessionMeta.value) load()
    } else {
      data.value = null
      load()
    }
  },
  { immediate: true },
)
</script>

<template>
  <div class="flex flex-col gap-5">
    <SectionHeader
      :title="title"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        only-icon
        size="small"
        type="tertiary-alternative-text"
        :disabled="anyBusy"
        @click="goBack"
      />
    </SectionHeader>
    <div
      v-if="wizard"
      class="grid grid-cols-3 gap-2 rounded-lg border border-gray-20 bg-gray-10 p-3 text-sm"
    >
      <div class="text-primary">1. {{ t("Session information") }}</div>
      <div :class="isCourses ? 'font-semibold text-primary' : 'text-gray-70'">2. {{ t("Courses") }}</div>
      <div :class="!isCourses ? 'font-semibold text-primary' : 'text-gray-70'">3. {{ t("Users") }}</div>
    </div>
    <Message
      v-if="error"
      severity="error"
      :closable="false"
      >{{ error }}</Message
    >
    <p
      v-if="loading && !data"
      role="status"
    >
      {{ t("Loading...") }}
    </p>
    <div
      v-if="sessionMeta"
      class="flex flex-wrap items-center justify-between gap-3"
    >
      <div class="min-w-0">
        <h3
          class="text-lg font-semibold text-gray-90"
          data-testid="session-enrollment-title"
        >
          {{ sessionMeta.title }}
        </h3>
        <p
          v-if="isCopy"
          class="text-sm text-gray-70"
        >
          {{
            t(
              enrollmentMethod === "teachers"
                ? "Enroll trainers from existing sessions"
                : "Enroll students from existing sessions",
            )
          }}
        </p>
      </div>
      <div class="flex flex-wrap items-center justify-end gap-3">
        <span
          v-if="data && !isCopy"
          class="text-sm text-gray-70"
        >
          {{ t(isCourses ? "Courses" : isClasses ? "Classes" : "Users") }}: {{ data.existingCount }}
        </span>
        <div
          v-if="!isCourses && !sessionMeta.readOnly"
          class="flex flex-wrap items-center gap-2"
          role="group"
          :aria-label="t('Other enrollment methods')"
        >
          <BaseButton
            :label="t('Users')"
            name="session_enrollment_users"
            icon="account"
            only-icon
            size="small"
            :type="enrollmentMethod === 'users' ? 'primary' : 'primary-text'"
            :aria-pressed="enrollmentMethod === 'users'"
            :disabled="anyBusy || anyUncertain"
            @click="switchMethod('users')"
          />
          <BaseButton
            v-if="sessionMeta.canEnrollClasses"
            :label="t('Enrolment by classes')"
            name="session_enrollment_classes"
            icon="account-group"
            only-icon
            size="small"
            :type="isClasses ? 'primary' : 'primary-text'"
            :aria-pressed="isClasses"
            :disabled="anyBusy || anyUncertain"
            @click="switchMethod('classes')"
          />
          <span
            class="mx-1 h-6 w-px bg-gray-20"
            aria-hidden="true"
          />
          <BaseButton
            :label="t('Enroll trainers from existing sessions')"
            name="session_enrollment_copy_teachers"
            icon="human-male-board"
            only-icon
            size="small"
            :type="enrollmentMethod === 'teachers' ? 'primary' : 'primary-text'"
            :aria-pressed="enrollmentMethod === 'teachers'"
            :disabled="anyBusy || anyUncertain"
            @click="switchMethod('teachers')"
          />
          <BaseButton
            :label="t('Enroll students from existing sessions')"
            name="session_enrollment_copy_students"
            icon="account-multiple-plus"
            only-icon
            size="small"
            :type="enrollmentMethod === 'students' ? 'primary' : 'primary-text'"
            :aria-pressed="enrollmentMethod === 'students'"
            :disabled="anyBusy || anyUncertain"
            @click="switchMethod('students')"
          />
        </div>
      </div>
    </div>
    <Message
      v-if="sessionMeta?.readOnly"
      severity="warn"
      :closable="false"
      >{{ t("Shared sessions cannot be modified from this form.") }}</Message
    >
    <div
      v-if="sessionMeta && visitedCopy.teachers && !isCourses"
      v-show="enrollmentMethod === 'teachers'"
      :key="`teachers-${sessionId}`"
    >
      <SessionEnrollmentCopy
        ref="teacherCopy"
        :session-id="sessionId"
        kind="teachers"
        :session-title="sessionMeta.title"
        :read-only="sessionMeta.readOnly"
        :active="enrollmentMethod === 'teachers'"
        :wizard="wizard"
        @back="goBack"
        @finish="finish"
      />
    </div>
    <div
      v-if="sessionMeta && visitedCopy.students && !isCourses"
      v-show="enrollmentMethod === 'students'"
      :key="`students-${sessionId}`"
    >
      <SessionEnrollmentCopy
        ref="studentCopy"
        :session-id="sessionId"
        kind="students"
        :session-title="sessionMeta.title"
        :read-only="sessionMeta.readOnly"
        :active="enrollmentMethod === 'students'"
        :wizard="wizard"
        @back="goBack"
        @finish="finish"
      />
    </div>
    <div
      v-if="data && !isCopy"
      class="flex flex-col gap-4"
    >
      <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <section class="min-w-0 overflow-hidden rounded-lg border border-gray-20 bg-white">
          <div class="border-b border-gray-20 bg-gray-10 px-4 py-3 font-semibold">
            {{ t(isCourses ? "Available courses" : isClasses ? "Available classes" : "Available users") }}
          </div>
          <form
            class="flex items-start gap-2 border-b border-gray-20 p-3"
            @submit.prevent="search"
          >
            <div class="min-w-0 flex-1">
              <BaseInputText
                id="session-enrollment-search"
                v-model="query"
                name="q"
                :label="t(isCourses ? 'Search courses' : isClasses ? 'Search classes' : 'Search users')"
                maxlength="150"
                :disabled="saving"
              />
            </div>
            <BaseButton
              :label="t('Search')"
              name="session_enrollment_search"
              icon="search"
              type="primary"
              is-submit
              :disabled="loading || saving"
            />
          </form>
          <div
            class="h-80 overflow-y-auto p-2"
            data-testid="session-enrollment-available"
            :aria-busy="loading"
          >
            <p
              v-if="!data.items.length && !loading"
              class="p-3 text-sm text-gray-70"
            >
              {{ t("No results found") }}
            </p>
            <div
              v-for="item in data.items"
              :key="item.id"
              class="rounded-md border px-3 py-2"
              :class="selected.has(item.id) ? 'border-primary bg-gray-10' : 'border-transparent hover:bg-gray-10'"
            >
              <BaseCheckbox
                :id="`session-option-${item.id}`"
                :name="`session-option-${item.id}`"
                :label="item.label"
                :model-value="selected.has(item.id)"
                :disabled="
                  saving || loading || anyUncertain || data.readOnly || (!selected.has(item.id) && chosen.length >= 200)
                "
                @update:model-value="toggle(item, $event)"
              />
            </div>
          </div>
          <div class="flex items-center justify-center gap-3 border-t border-gray-20 p-2 text-sm">
            <BaseButton
              :label="t('Previous')"
              name="session_enrollment_previous"
              icon="chevron-left"
              only-icon
              size="small"
              type="tertiary-alternative-text"
              :disabled="page <= 1 || loading || saving"
              @click="previous"
            />
            <span aria-live="polite">{{ t("Page") }} {{ page }}</span>
            <BaseButton
              :label="t('Next')"
              name="session_enrollment_next"
              icon="chevron-right"
              only-icon
              size="small"
              type="tertiary-alternative-text"
              :disabled="!data.hasMore || loading || saving"
              @click="next"
            />
          </div>
        </section>
        <section class="min-w-0 overflow-hidden rounded-lg border border-gray-20 bg-white">
          <div
            class="flex items-center justify-between gap-2 border-b border-gray-20 bg-gray-10 px-4 py-3 font-semibold"
          >
            <span>{{ t(isCourses ? "Selected courses" : isClasses ? "Selected classes" : "Selected users") }}</span
            ><span class="text-sm font-normal">{{ chosen.length }} / 200</span>
          </div>
          <div
            class="h-80 overflow-y-auto p-2"
            data-testid="session-enrollment-selected"
          >
            <p
              v-if="!chosen.length"
              class="p-3 text-sm text-gray-70"
            >
              {{ t(isCourses ? "No courses selected" : isClasses ? "No classes selected" : "No users selected") }}
            </p>
            <div
              v-for="item in chosen"
              :key="item.id"
              class="flex items-center justify-between gap-2 border-b border-gray-20 px-3 py-2"
            >
              <span class="min-w-0 break-words text-sm">{{ item.label }}</span>
              <BaseButton
                :label="t('Remove')"
                :id="`session-remove-${item.id}`"
                icon="close"
                only-icon
                size="small"
                type="tertiary-alternative-text"
                :disabled="saving"
                @click="remove(item)"
              />
            </div>
          </div>
          <div class="flex justify-end border-t border-gray-20 p-2">
            <BaseButton
              :label="t('Clear selection')"
              name="session_enrollment_clear"
              type="tertiary-alternative"
              :disabled="!chosen.length || saving"
              @click="clearSelection"
            />
          </div>
        </section>
      </div>
      <div
        v-if="isCourses"
        class="flex flex-col gap-3 rounded-lg border border-gray-20 p-4"
      >
        <h3 class="font-semibold">{{ t("Import options") }}</h3>
        <BaseCheckbox
          id="copy_evaluation"
          v-model="copyEvaluation"
          name="copy_evaluation"
          :label="t('Import gradebook from base course')"
          :disabled="saving || data.readOnly"
        />
        <BaseCheckbox
          id="import_teachers_as_course_coach"
          v-model="copyTeachers"
          name="import_teachers_as_course_coach"
          :label="t('Import course teachers as course tutors in the session')"
          :disabled="saving || data.readOnly"
        />
        <BaseCheckbox
          id="import_assignments"
          v-model="importAssignments"
          name="import_assignments"
          :label="t('Import assignments from base course')"
          :disabled="saving || data.readOnly"
        />
      </div>
      <LayoutFormButtons>
        <BaseButton
          :label="t('Back')"
          icon="arrow-left"
          type="tertiary-alternative"
          :disabled="saving"
          @click="goBack"
        />
        <BaseButton
          v-if="wizard && data.readOnly"
          :label="t('Session overview')"
          :to-url="overviewUrl"
          type="primary"
        />
        <BaseButton
          v-else
          :label="t(isClasses ? 'Add' : wizard ? (isCourses ? 'Next step' : 'Finish session creation') : 'Add')"
          name="session_enrollment_submit"
          :icon="wizard && isCourses ? 'arrow-right' : 'check'"
          icon-position="right"
          type="success"
          :disabled="saving || loading || anyUncertain || data.readOnly || ((!wizard || isClasses) && !chosen.length)"
          :is-loading="saving"
          @click="submit"
        />
      </LayoutFormButtons>
    </div>
  </div>
</template>
