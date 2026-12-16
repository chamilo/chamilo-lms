<script setup>
import { computed, ref, watch } from "vue"
import { useRoute } from "vue-router"
import { useI18n } from "vue-i18n"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const { t } = useI18n()
const route = useRoute()
const { requireConfirmation } = useConfirmation()
const sessionId = computed(() => {
  const id = route.query.id_session
  return typeof id === "string" && /^\d+$/.test(id) && Number.isSafeInteger(Number(id)) ? Number(id) : 0
})
const courseId = computed(() => {
  const id = route.query.course_id
  return typeof id === "string" && /^\d+$/.test(id) && Number.isSafeInteger(Number(id)) ? Number(id) : 0
})
const overview = computed(() => ({ name: "AdminSessionOverview", query: { id_session: String(sessionId.value) } }))
const returnRoute = computed(() => ({
  ...overview.value,
  name: route.query.from === "course-list" ? "AdminSessionCourseList" : "AdminSessionOverview",
}))
const enrollRoute = computed(() => ({
  name: "AdminSessionCourseEnroll",
  query: {
    id_session: String(sessionId.value),
    course_id: String(courseId.value),
    from: "course-users",
    parent: route.query.from === "course-list" ? "course-list" : undefined,
  },
}))
const data = ref(null)
const selected = ref([])
const rows = ref(20)
const offset = ref(0)
const sortField = ref("")
const sortOrder = ref(1)
const tableKey = ref(0)
const loading = ref(false)
const saving = ref(false)
const uncertain = ref(false)
const error = ref("")
const success = ref(false)
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
let sequence = 0

async function load() {
  const current = ++sequence
  if (!sessionId.value || !courseId.value) {
    error.value = t("Invalid selection.")
    return
  }
  loading.value = true
  error.value = ""
  selected.value = []
  try {
    const response = await baseService.get(
      `/admin/session-course-actions-data/${sessionId.value}/${courseId.value}/users`,
      {
        ...context,
        offset: offset.value,
        limit: Math.min(rows.value, 100),
        sort: sortField.value,
        direction: sortOrder.value === -1 ? "desc" : "asc",
      },
      config,
    )
    if (current !== sequence) return
    if (!Array.isArray(response.items)) throw new Error("Invalid session course list response")
    data.value = response
    if (!sortField.value) sortField.value = response.defaultSort
    uncertain.value = false
  } catch (exception) {
    if (current !== sequence) return
    data.value = null
    error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    if (current === sequence) loading.value = false
  }
}

function onPage(event) {
  if (saving.value) return
  rows.value = Math.min(event.rows, 100)
  offset.value = event.rows > 100 ? 0 : event.first
  if (event.rows > 100) tableKey.value++
  load()
}

function onSort() {
  if (saving.value) return
  offset.value = 0
  load()
}

function confirmRemove(items) {
  if (
    !data.value ||
    data.value.readOnly ||
    loading.value ||
    saving.value ||
    uncertain.value ||
    !items.length ||
    !items.every((item) => item.canRemove)
  )
    return
  const id = sessionId.value
  const course = courseId.value
  const ids = items.map((item) => item.id)
  requireConfirmation({
    message: `${t("Please confirm your choice")}: ${items.map((item) => item.username).join(", ")}`,
    accept: () => {
      if (id === sessionId.value && course === courseId.value) remove(ids)
    },
  })
}

async function remove(ids) {
  if (saving.value || loading.value || uncertain.value || data.value?.readOnly) return
  const id = sessionId.value
  const course = courseId.value
  saving.value = true
  error.value = ""
  success.value = false
  try {
    await baseService.post(
      `/admin/session-overview-data/${id}`,
      { action: "course-users-remove", id: course, ids },
      {},
      { ...config, params: context },
    )
    if (id !== sessionId.value || course !== courseId.value) return
    offset.value = 0
    tableKey.value++
    await load()
    success.value = Boolean(data.value)
  } catch (exception) {
    if (id !== sessionId.value || course !== courseId.value) return
    uncertain.value =
      !exception?.response || exception.response.status >= 500 || Boolean(exception.response.data?.uncertain)
    error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    saving.value = false
  }
}

watch(
  [sessionId, courseId],
  () => {
    data.value = null
    const initialOffset = Number(route.query.offset || 0)
    offset.value =
      Number.isSafeInteger(initialOffset) && initialOffset >= 0 && initialOffset % 20 === 0 ? initialOffset : 0
    sortField.value = ""
    sortOrder.value = 1
    rows.value = 20
    tableKey.value++
    success.value = false
    load()
  },
  { immediate: true },
)
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="t('Users')"
      :show-student-view-button="false"
    >
      <BaseButton
        v-if="data && !data.readOnly"
        :label="t('Add a user')"
        :route="enrollRoute"
        icon="user-add"
        type="success"
        only-icon
        size="small"
      />
      <BaseButton
        v-if="data"
        :label="t('Course')"
        :to-url="data.homeUrl"
        icon="home"
        type="primary-text"
        only-icon
        size="small"
      />
      <BaseButton
        :label="t('Session overview')"
        :route="overview"
        icon="list"
        type="primary-text"
        only-icon
        size="small"
      />
      <BaseButton
        :label="t('Back')"
        :route="returnRoute"
        icon="back"
        type="tertiary-alternative-text"
        only-icon
        size="small"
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
      >{{ t("Update successful") }}</Message
    >
    <BaseButton
      v-if="uncertain"
      :label="t('Refresh')"
      icon="refresh"
      type="primary-text"
      @click="load"
    />
    <p
      v-if="loading && !data"
      role="status"
    >
      {{ t("Loading...") }}
    </p>
    <template v-if="data">
      <div class="grid gap-3 rounded-lg border border-gray-20 bg-gray-10 p-4 md:grid-cols-2">
        <div>
          <p class="text-sm text-gray-70">{{ t("Session") }}</p>
          <p class="font-semibold">{{ data.sessionTitle }}</p>
        </div>
        <div>
          <p class="text-sm text-gray-70">{{ t("Course") }}</p>
          <p class="font-semibold">{{ data.courseTitle }}</p>
        </div>
      </div>
      <Message
        v-if="data.readOnly"
        severity="warn"
        :closable="false"
        >{{ t("Read-only view") }}</Message
      >
      <BaseTable
        :key="tableKey"
        :first="offset"
        v-model:rows="rows"
        v-model:selected-items="selected"
        v-model:sort-field="sortField"
        v-model:sort-order="sortOrder"
        :values="data.items"
        :total-items="data.total"
        :is-loading="loading || saving"
        :lazy="true"
        data-key="id"
        :text-for-empty="t('No users found')"
        @page="onPage"
        @sort="onSort"
      >
        <Column
          v-if="!data.readOnly"
          selection-mode="multiple"
          header-style="width: 3rem"
        />
        <Column
          v-if="data.firstNameFirst"
          field="firstname"
          :header="t('First name')"
          sortable
        />
        <Column
          field="lastname"
          :header="t('Last name')"
          sortable
        />
        <Column
          v-if="!data.firstNameFirst"
          field="firstname"
          :header="t('First name')"
          sortable
        />
        <Column
          field="username"
          :header="t('Login')"
          sortable
        />
        <Column
          field="status"
          :header="t('Status')"
          sortable
        >
          <template #body="{ data: user }">{{ t(user.course_status === 2 ? "Course tutor" : "Learner") }}</template>
        </Column>
        <Column :header="t('Detail')">
          <template #body="{ data: user }">
            <div class="flex justify-end">
              <BaseButton
                v-if="!data.readOnly && user.canRemove"
                :label="t('Delete')"
                icon="delete"
                type="danger-text"
                only-icon
                size="small"
                :disabled="loading || saving || uncertain"
                @click="confirmRemove([user])"
              />
            </div>
          </template>
        </Column>
      </BaseTable>
      <div
        v-if="!data.readOnly"
        class="flex justify-end"
      >
        <BaseButton
          :label="t('Delete')"
          icon="delete"
          type="danger"
          :disabled="!selected.length || !selected.every((item) => item.canRemove) || loading || saving || uncertain"
          @click="confirmRemove(selected)"
        />
      </div>
    </template>
  </div>
</template>
