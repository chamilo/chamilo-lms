<script setup>
import { computed, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import Listbox from "primevue/listbox"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import baseService from "../../services/baseService"
import { useConfirmation } from "../../composables/useConfirmation"

const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const endpoint = "/admin/course-enrollment-data"
const config = { skipCourseContext: true }
const userLetter = ref("")
const courseLetter = ref("")
const fields = ref([])
const filters = ref({})
const users = ref([])
const courses = ref([])
const userIds = ref([])
const courseCodes = ref([])
const loading = ref(false)
const saving = ref(false)
const ready = ref(false)
const error = ref("")
const results = ref([])
const letters = computed(() => [
  { label: t("All"), value: "" },
  ...Array.from("ABCDEFGHIJKLMNOPQRSTUVWXYZ", (value) => ({ label: value, value })),
])
const canEnroll = computed(
  () => ready.value && !loading.value && !saving.value && userIds.value.length > 0 && courseCodes.value.length > 0,
)
const statusLabels = {
  enrolled: "Registered",
  existing: "Already registered in course",
  skipped: "Skipped",
  error: "Error",
}
const errorKeys = new Set([
  "Enrollment failed. Check the course list before retrying.",
  "Another course enrollment is in progress. Please try again later.",
  "Leave the course session before enrolling users.",
  "Invalid user or course selection.",
])
const successful = computed(
  () => results.value.length > 0 && results.value.every((row) => ["enrolled", "existing"].includes(row.status)),
)

// Listbox is not covered by the platform's base component styles.
// Keep its appearance local to this view and preserve the native selection semantics.
const listboxPt = {
  header: { class: "border-b border-gray-20 p-3" },
  listContainer: { class: "overflow-y-auto overscroll-contain" },
  list: { class: "m-0 list-none space-y-1 p-2" },
  option: ({ context }) => ({
    class: [
      "flex min-w-0 cursor-pointer items-center gap-3 rounded-md border px-3 py-2 text-sm transition-colors",
      context.selected
        ? "border-primary bg-gray-10 font-medium text-primary"
        : "border-transparent text-gray-90 hover:bg-gray-10",
      context.focused ? "ring-1 ring-inset ring-primary" : "",
    ],
  }),
  optionCheckIcon: { class: "h-5 w-5 shrink-0 rounded border border-primary bg-primary p-1 text-white" },
  optionBlankIcon: { class: "h-5 w-5 shrink-0 rounded border border-gray-50 bg-white p-1" },
  emptyMessage: { class: "px-3 py-6 text-center text-sm text-gray-70" },
}

function retainSelected(previous, next, selected, key) {
  const options = new Map(next.map((item) => [item[key], item]))
  for (const item of previous) {
    if (selected.includes(item[key]) && !options.has(item[key])) options.set(item[key], item)
  }
  return [...options.values()]
}

async function load(initial = false) {
  if (loading.value || saving.value) return
  loading.value = true
  error.value = ""
  ready.value = false
  try {
    const params = initial ? {} : { userLetter: userLetter.value, courseLetter: courseLetter.value, ...filters.value }
    const data = await baseService.get(endpoint, params, config)
    if (!Array.isArray(data.users) || !Array.isArray(data.courses) || !Array.isArray(data.fields)) {
      throw new Error("Invalid course enrollment options response")
    }
    userLetter.value = data.userLetter
    courseLetter.value = data.courseLetter
    fields.value = data.fields
    filters.value = Object.fromEntries(data.fields.map((field) => [field.key, filters.value[field.key] || "0"]))
    users.value = retainSelected(users.value, data.users, userIds.value, "id")
    courses.value = retainSelected(courses.value, data.courses, courseCodes.value, "code")
    ready.value = true
  } catch (exception) {
    error.value = exception?.response?.data?.error || t("An error occurred. Please try again.")
  } finally {
    loading.value = false
  }
}

function clearSelection() {
  userIds.value = []
  courseCodes.value = []
}

function confirmEnrollment() {
  if (!canEnroll.value) return
  const ids = [...userIds.value]
  const codes = [...courseCodes.value]
  requireConfirmation({
    message: `${t("Add to the course(s)")}? ${t("Users")}: ${ids.length} — ${t("Courses")}: ${codes.length}`,
    accept: () => enroll(ids, codes),
  })
}

async function enroll(ids, codes) {
  if (saving.value || loading.value) return
  saving.value = true
  error.value = ""
  results.value = []
  try {
    const data = await baseService.post(
      endpoint,
      new URLSearchParams({
        userIds: JSON.stringify(ids),
        courseCodes: JSON.stringify(codes),
      }),
      {},
      { ...config, timeout: 0 },
    )
    if (!Array.isArray(data.results)) throw new Error("Invalid course enrollment response")
    results.value = data.results
    if (successful.value) {
      clearSelection()
    }
  } catch (exception) {
    error.value = exception?.response?.data?.error || t("Enrollment failed. Check the course list before retrying.")
  } finally {
    saving.value = false
  }
}

onMounted(() => load(true))
</script>

<template>
  <div class="flex flex-col gap-6">
    <SectionHeader
      :title="t('Add users to course')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Enrolment by classes')"
        icon="sessions"
        type="primary-text"
        :route="{ name: 'AdminUsergroupList' }"
      />
      <BaseButton
        :label="t('Back')"
        icon="back"
        only-icon
        size="small"
        type="tertiary-alternative-text"
        :route="{ name: 'AdminCoursesSection' }"
      />
    </SectionHeader>
    <p
      v-if="error"
      class="text-danger"
      role="alert"
    >
      {{ errorKeys.has(error) ? t(error) : error }}
    </p>
    <p
      v-if="loading"
      role="status"
    >
      {{ t("Loading") }}
    </p>
    <fieldset
      :disabled="loading || saving"
      class="flex flex-col gap-4"
    >
      <form
        class="flex flex-col gap-4 rounded-lg border border-gray-25 bg-white p-4"
        @submit.prevent="load()"
      >
        <div
          v-if="fields.length"
          class="flex flex-col gap-3"
        >
          <h2 class="text-lg font-semibold">{{ t("Filter users") }}</h2>
          <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
            <BaseSelect
              v-for="field in fields"
              :id="field.key"
              :key="field.key"
              :model-value="filters[field.key] || '0'"
              :name="field.key"
              :label="field.label"
              :options="[{ label: t('Select'), value: '0' }, ...field.options]"
              filter
              @update:model-value="filters[field.key] = $event"
            />
          </div>
        </div>
        <div class="grid items-end gap-4 md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto]">
          <BaseSelect
            id="enrollment-user-letter"
            v-model="userLetter"
            name="userLetter"
            :label="t('First letter (last name)')"
            :options="letters"
          />
          <BaseSelect
            id="enrollment-course-letter"
            v-model="courseLetter"
            name="courseLetter"
            :label="t('First letter (code)')"
            :options="letters"
          />
          <div class="flex justify-end">
            <BaseButton
              :label="t('Filter')"
              icon="search"
              type="primary"
              is-submit
              :is-loading="loading"
              :disabled="saving"
            />
          </div>
        </div>
      </form>
      <div
        v-if="ready"
        class="grid gap-4 md:grid-cols-2"
      >
        <section class="min-w-0 overflow-hidden rounded-lg border border-gray-25 bg-white">
          <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-20 bg-gray-10 px-4 py-3">
            <h2
              id="enrollment-users-label"
              class="text-lg font-semibold"
            >
              {{ t("User list") }}
            </h2>
            <span
              class="rounded-full border border-gray-25 bg-white px-3 py-1 text-sm font-medium text-gray-90"
              aria-live="polite"
            >
              {{ t("Selected") }}: {{ userIds.length }} / {{ users.length }}
            </span>
          </div>
          <Listbox
            id="enrollment-users"
            v-model="userIds"
            :options="users"
            option-label="label"
            option-value="id"
            aria-labelledby="enrollment-users-label"
            :filter-placeholder="t('Search users')"
            :empty-message="t('No users found')"
            :empty-filter-message="t('No results found')"
            :meta-key-selection="false"
            :disabled="saving || loading"
            :pt="listboxPt"
            :list-style="{ height: '22rem' }"
            scroll-height="22rem"
            class="w-full"
            multiple
            filter
            checkmark
          >
            <template #option="{ option }">
              <span
                class="min-w-0 flex-1 truncate"
                :title="option.label"
                >{{ option.label }}</span
              >
            </template>
          </Listbox>
        </section>
        <section class="min-w-0 overflow-hidden rounded-lg border border-gray-25 bg-white">
          <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-20 bg-gray-10 px-4 py-3">
            <h2
              id="enrollment-courses-label"
              class="text-lg font-semibold"
            >
              {{ t("Course list") }}
            </h2>
            <span
              class="rounded-full border border-gray-25 bg-white px-3 py-1 text-sm font-medium text-gray-90"
              aria-live="polite"
            >
              {{ t("Selected") }}: {{ courseCodes.length }} / {{ courses.length }}
            </span>
          </div>
          <Listbox
            id="enrollment-courses"
            v-model="courseCodes"
            :options="courses"
            option-label="label"
            option-value="code"
            aria-labelledby="enrollment-courses-label"
            :filter-placeholder="t('Search courses')"
            :empty-message="t('No courses found')"
            :empty-filter-message="t('No results found')"
            :meta-key-selection="false"
            :disabled="saving || loading"
            :pt="listboxPt"
            :list-style="{ height: '22rem' }"
            scroll-height="22rem"
            class="w-full"
            multiple
            filter
            checkmark
          >
            <template #option="{ option }">
              <span
                class="min-w-0 flex-1 truncate"
                :title="option.label"
                >{{ option.label }}</span
              >
            </template>
          </Listbox>
        </section>
      </div>
      <div
        v-if="ready"
        class="flex flex-wrap items-center justify-between gap-4 rounded-lg border border-gray-25 bg-gray-10 p-4"
      >
        <p
          class="text-sm font-medium text-gray-90"
          aria-live="polite"
        >
          {{ t("Users") }}: {{ userIds.length }} <span aria-hidden="true">×</span> {{ t("Courses") }}:
          {{ courseCodes.length }}
        </p>
        <div class="flex flex-wrap justify-end gap-3">
          <BaseButton
            :label="t('Clear selection')"
            icon="close"
            type="tertiary-alternative"
            :disabled="saving"
            @click="clearSelection"
          />
          <BaseButton
            name="enroll_users"
            :label="t('Add to the course(s)')"
            icon="user-add"
            type="success"
            :disabled="!canEnroll"
            :is-loading="saving"
            @click="confirmEnrollment"
          />
        </div>
      </div>
    </fieldset>
    <section
      v-if="results.length"
      class="flex flex-col gap-3"
    >
      <SectionHeader
        :title="t('Results and feedback')"
        :show-student-view-button="false"
      />
      <p
        v-if="successful"
        class="text-success"
        role="status"
      >
        {{ t("The selected users are subscribed to the selected course") }}
      </p>
      <BaseTable
        :values="results"
        :total-items="results.length"
      >
        <Column
          field="user"
          :header="t('User')"
        />
        <Column
          field="course"
          :header="t('Course')"
        />
        <Column :header="t('Status')">
          <template #body="{ data }">
            <span :class="data.status === 'error' ? 'text-danger' : data.status === 'enrolled' ? 'text-success' : ''">{{
              t(statusLabels[data.status])
            }}</span>
          </template>
        </Column>
        <Column
          field="message"
          :header="t('Message')"
        />
      </BaseTable>
    </section>
  </div>
</template>
