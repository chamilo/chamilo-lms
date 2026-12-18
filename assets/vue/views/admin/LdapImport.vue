<script setup>
import { computed, onMounted, ref, watch } from "vue"
import { onBeforeRouteLeave, useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import Column from "primevue/column"
import Message from "primevue/message"
import BaseAutocomplete from "../../components/basecomponents/BaseAutocomplete.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const props = defineProps({
  mode: { type: String, required: true },
})
const { t, te } = useI18n()
const route = useRoute()
const router = useRouter()
const { requireConfirmation } = useConfirmation()
const endpoint = "/admin/ldap-import-data"
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const isCourse = computed(() => props.mode === "course")
const title = computed(() =>
  isCourse.value ? "Import LDAP users into a course" : "Import LDAP users into the platform",
)
const queryString = (key, fallback = "") => (typeof route.query[key] === "string" ? route.query[key] : fallback)
const username = ref(queryString("username"))
const firstname = ref(queryString("firstname"))
const lastname = ref(queryString("lastname"))
const type = ref(["all", "employee", "student"].includes(route.query.type) ? route.query.type : "all")
const ou = ref(queryString("ou", String(new Date().getFullYear())))
const course = ref(null)
const options = ref(null)
const items = ref([])
const selected = ref([])
const selectable = computed({
  get: () => selected.value,
  set: (rows) => {
    selected.value = (rows ?? []).filter((row) => row.status !== "blocked")
  },
})
const previewed = ref(false)
const loading = ref(false)
const saving = ref(false)
const results = ref(null)
const error = ref("")
const locked = computed(() => loading.value || saving.value)
const enabled = computed(() => options.value?.enabled && options.value?.available)
const ready = computed(
  () => enabled.value && !locked.value && (!isCourse.value || Boolean(ou.value?.trim() && course.value?.id)),
)
const eligible = computed(() => items.value.filter((item) => item.status !== "blocked"))
const blockedCount = computed(() => items.value.length - eligible.value.length)
const canImport = computed(
  () =>
    ready.value &&
    previewed.value &&
    !results.value &&
    selected.value.length > 0 &&
    selected.value.length <= 200 &&
    selected.value.every((item) => item.status !== "blocked"),
)
const types = computed(() => [
  { value: "all", label: t("All") },
  { value: "employee", label: t("Trainer") },
  { value: "student", label: t("Learner") },
])
const statusLabels = {
  new: "Add users",
  update: "Update",
  existing: "Existing account",
  blocked: "Not allowed",
  created: "Created",
  updated: "Updated",
  unchanged: "Unchanged",
  enrolled: "Enrolled",
  error: "Error",
  skipped: "Skipped",
}
const statusText = (status, enrollment = false) =>
  t(enrollment && status === "existing" ? "Already enrolled" : statusLabels[status] || status)
const hasErrors = computed(() =>
  results.value?.some((row) => row.account === "error" || row.account === "skipped" || row.enrollment === "error"),
)

function report(exception) {
  error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
}
function reset() {
  items.value = []
  selected.value = []
  previewed.value = false
  results.value = null
  error.value = ""
}
watch([username, firstname, lastname, type, ou, course], reset)
watch(() => props.mode, reset)
async function findCourses(q) {
  try {
    const data = await baseService.get(`${endpoint}/courses`, { ...context, q }, config)
    return data.items
  } catch (exception) {
    report(exception)
    return []
  }
}
function payload() {
  return isCourse.value
    ? { ou: ou.value.trim(), courseId: course.value?.id || 0 }
    : {
        username: username.value.trim(),
        firstname: firstname.value.trim(),
        lastname: lastname.value.trim(),
        type: type.value,
      }
}
async function preview() {
  if (!ready.value) return
  reset()
  loading.value = true
  try {
    const mode = props.mode
    const filters = payload()
    const data = await baseService.post(`${endpoint}/${mode}/preview`, filters, {}, { ...config, params: context })
    if (mode !== props.mode || JSON.stringify(filters) !== JSON.stringify(payload())) return
    items.value = data.items
    previewed.value = true
  } catch (exception) {
    report(exception)
  } finally {
    loading.value = false
  }
}
function confirmImport(rows = selected.value) {
  if (
    !ready.value ||
    !previewed.value ||
    results.value ||
    !rows.length ||
    rows.length > 200 ||
    rows.some((item) => item.status === "blocked")
  )
    return
  const filters = payload()
  const mode = props.mode
  const data = { ...filters, usernames: rows.map(({ username }) => username), confirmed: true }
  requireConfirmation({
    message: t(
      isCourse.value
        ? "Import the selected LDAP learners into this course?"
        : "Import or update the selected LDAP users?",
    ),
    accept: () => {
      if (
        ready.value &&
        previewed.value &&
        !results.value &&
        mode === props.mode &&
        JSON.stringify(filters) === JSON.stringify(payload()) &&
        data.usernames.every((name) => eligible.value.some((item) => item.username === name))
      ) {
        execute(mode, data)
      }
    },
  })
}
async function execute(mode, data) {
  saving.value = true
  error.value = ""
  try {
    const response = await baseService.post(`${endpoint}/${mode}/execute`, data, {}, { ...config, params: context })
    results.value = response.results
    selected.value = []
  } catch (exception) {
    previewed.value = false
    report(exception)
  } finally {
    saving.value = false
  }
}
function navigate() {
  router.push({ name: isCourse.value ? "AdminCoursesSection" : "AdminUsersSection" })
}
function openCourse() {
  if (course.value?.id) router.push({ name: "AdminCourseInformation", params: { id: course.value.id } })
}
onBeforeRouteLeave(() => !saving.value)
onMounted(async () => {
  loading.value = true
  try {
    options.value = await baseService.get(endpoint, context, config)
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
      :title="t(title)"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        type="tertiary-alternative-text"
        only-icon
        size="small"
        :disabled="locked"
        @click="navigate"
      />
    </SectionHeader>
    <Message
      v-if="error"
      severity="error"
      :closable="false"
      >{{ error }}</Message
    >
    <Message
      v-if="options && !enabled"
      severity="warn"
      :closable="false"
      >{{ t("LDAP is not available on this portal.") }}</Message
    >
    <template v-if="enabled">
      <Message
        v-if="isCourse"
        severity="info"
        :closable="false"
        >{{ t("Select a filter to find a matching string at the end of the OU attribute") }}</Message
      >
      <form
        class="rounded-lg border border-gray-200 p-4 flex flex-col gap-4"
        @submit.prevent="preview"
      >
        <template v-if="isCourse">
          <BaseInputText
            id="ldap-ou"
            v-model="ou"
            name="ou"
            :label="t('The OU attribute filter')"
            :disabled="locked"
            maxlength="100"
          />
          <BaseAutocomplete
            id="ldap-course"
            v-model="course"
            :label="t('Course')"
            :search="findCourses"
            option-label="label"
            :disabled="locked"
          />
        </template>
        <template v-else>
          <BaseInputText
            id="ldap-username"
            v-model="username"
            name="username"
            :label="t('Username')"
            :disabled="locked"
            maxlength="100"
          />
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <BaseInputText
              id="ldap-firstname"
              v-model="firstname"
              name="firstname"
              :label="t('First name')"
              :disabled="locked"
              maxlength="100"
              :class="{ 'order-2': !options.westernNameOrder }"
            />
            <BaseInputText
              id="ldap-lastname"
              v-model="lastname"
              name="lastname"
              :label="t('Last name')"
              :disabled="locked"
              maxlength="100"
            />
          </div>
          <BaseSelect
            id="ldap-type"
            v-model="type"
            name="type"
            :label="t('Status')"
            :options="types"
            :disabled="locked"
          />
        </template>
        <div class="flex justify-end">
          <BaseButton
            :label="t('Search')"
            icon="search"
            type="primary"
            :disabled="!ready"
            is-submit
          />
        </div>
      </form>
      <template v-if="previewed && !results">
        <h2 class="text-lg font-semibold">{{ t(isCourse ? "Select learners" : "Search for LDAP users") }}</h2>
        <p>{{ t("Select up to 200 LDAP users per import.") }}</p>
        <Message
          v-if="blockedCount"
          severity="warn"
          :closable="false"
          >{{ blockedCount }} · {{ t("Some LDAP accounts cannot be imported on this portal.") }}</Message
        >
        <BaseTable
          v-model:selected-items="selectable"
          :values="items"
          data-key="username"
          :text-for-empty="t('No data available')"
          :is-loading="locked"
        >
          <Column
            selection-mode="multiple"
            header-style="width: 3rem"
          />
          <Column
            :header="t('Login')"
            field="username"
            sortable
          />
          <Column
            v-if="options.westernNameOrder"
            :header="t('First name')"
            field="firstname"
            sortable
          />
          <Column
            :header="t('Last name')"
            field="lastname"
            sortable
          />
          <Column
            v-if="!options.westernNameOrder"
            :header="t('First name')"
            field="firstname"
            sortable
          />
          <Column
            :header="t('E-mail')"
            field="email"
            sortable
          />
          <Column
            :header="t('Status')"
            field="status"
            sortable
          >
            <template #body="{ data }">{{ statusText(data.status) }}</template>
          </Column>
          <Column
            v-if="!isCourse"
            :header="t('Actions')"
          >
            <template #body="{ data }">
              <BaseButton
                :label="statusText(data.status)"
                :icon="data.status === 'update' ? 'refresh' : 'plus'"
                :type="data.status === 'new' ? 'success' : 'primary'"
                only-icon
                size="small"
                :disabled="locked || data.status === 'blocked'"
                @click="confirmImport([data])"
              />
            </template>
          </Column>
        </BaseTable>
        <p>{{ selected.length }} / {{ items.length }}</p>
        <div class="flex flex-wrap justify-end gap-2">
          <BaseButton
            :label="t('Back to start new search')"
            icon="back"
            type="secondary"
            :disabled="locked"
            @click="reset"
          />
          <BaseButton
            :label="t('Import')"
            icon="import"
            type="success"
            :disabled="!canImport"
            @click="confirmImport()"
          />
        </div>
      </template>
      <template v-if="results">
        <Message
          :severity="hasErrors ? 'warn' : 'success'"
          :closable="false"
        >
          {{ hasErrors ? t("Some LDAP users could not be imported.") : t("LDAP import completed.") }}
        </Message>
        <BaseTable
          :values="results"
          data-key="username"
        >
          <Column
            :header="t('Login')"
            field="username"
            sortable
          />
          <Column
            :header="t('Account')"
            field="account"
          >
            <template #body="{ data }">{{ statusText(data.account) }}</template>
          </Column>
          <Column
            v-if="isCourse"
            :header="t('Enrollment')"
            field="enrollment"
          >
            <template #body="{ data }">{{ statusText(data.enrollment, true) }}</template>
          </Column>
          <Column
            :header="t('Message')"
            field="message"
          >
            <template #body="{ data }">{{
              data.message && te(data.message) ? t(data.message) : data.message
            }}</template>
          </Column>
        </BaseTable>
        <div class="flex justify-end gap-2">
          <BaseButton
            :label="t('Back to start new search')"
            icon="back"
            type="secondary"
            @click="reset"
          />
          <BaseButton
            v-if="isCourse"
            :label="t('Course information')"
            icon="list"
            type="primary"
            @click="openCourse"
          />
          <BaseButton
            v-else
            :label="t('User list')"
            icon="list"
            type="primary"
            :route="{ name: 'AdminUserList' }"
          />
        </div>
      </template>
    </template>
  </div>
</template>
