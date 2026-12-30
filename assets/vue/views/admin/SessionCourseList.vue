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
const overview = computed(() => ({ name: "AdminSessionOverview", query: { id_session: String(sessionId.value) } }))
const addCourses = computed(() => ({
  name: "AdminSessionAddCourses",
  query: { id_session: String(sessionId.value), from: "course-list" },
}))
const data = ref(null)
const selected = ref([])
const rows = ref(20)
const offset = ref(0)
const sortField = ref("title")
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

function usersRoute(id) {
  return {
    name: "AdminSessionCourseUsers",
    query: { id_session: String(sessionId.value), course_id: String(id), from: "course-list" },
  }
}

function editRoute(id) {
  return {
    name: "AdminSessionCourseEdit",
    query: { id_session: String(sessionId.value), course_id: String(id), from: "course-list" },
  }
}

async function load() {
  const current = ++sequence
  if (!sessionId.value) {
    error.value = t("Invalid selection.")
    return
  }
  loading.value = true
  error.value = ""
  selected.value = []
  try {
    const response = await baseService.get(
      `/admin/session-courses-data/${sessionId.value}`,
      {
        ...context,
        offset: offset.value,
        limit: Math.min(rows.value, 200),
        sort: sortField.value,
        direction: sortOrder.value === -1 ? "desc" : "asc",
      },
      config,
    )
    if (current !== sequence) return
    if (!Array.isArray(response.items)) throw new Error("Invalid session course list response")
    data.value = response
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
  rows.value = Math.min(event.rows, 200)
  offset.value = event.rows > 200 ? 0 : event.first
  if (event.rows > 200) tableKey.value++
  load()
}

function onSort() {
  if (saving.value) return
  offset.value = 0
  load()
}

function confirmRemove(items) {
  if (!data.value || data.value.readOnly || loading.value || saving.value || uncertain.value || !items.length) return
  const id = sessionId.value
  const ids = items.map((item) => item.id)
  requireConfirmation({
    message: `${t("Unsubscribe selected courses from this session")}: ${items.map((item) => item.title).join(", ")}`,
    accept: () => {
      if (id === sessionId.value) remove(ids)
    },
  })
}

async function remove(ids) {
  if (saving.value || loading.value || uncertain.value || data.value?.readOnly) return
  const id = sessionId.value
  saving.value = true
  error.value = ""
  success.value = false
  try {
    await baseService.post(
      `/admin/session-overview-data/${id}`,
      { action: "remove-courses", ids },
      {},
      { ...config, params: context },
    )
    if (id !== sessionId.value) return
    offset.value = 0
    tableKey.value++
    await load()
    success.value = Boolean(data.value)
  } catch (exception) {
    if (id !== sessionId.value) return
    uncertain.value =
      !exception?.response || exception.response.status >= 500 || Boolean(exception.response.data?.uncertain)
    error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    saving.value = false
  }
}

watch(
  sessionId,
  () => {
    data.value = null
    const initialOffset = Number(route.query.offset || 0)
    offset.value =
      Number.isSafeInteger(initialOffset) && initialOffset >= 0 && initialOffset % 20 === 0 ? initialOffset : 0
    sortField.value = route.query.sort === "nbrUsers" ? "nbrUsers" : "title"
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
      :title="t('Courses in this session')"
      :show-student-view-button="false"
    >
      <BaseButton
        v-if="data && !data.readOnly"
        :label="t('Add courses to this session')"
        :route="addCourses"
        icon="plus"
        type="success"
        only-icon
        size="small"
      />
      <BaseButton
        :label="t('Session list')"
        :route="{ name: 'AdminSessionList' }"
        icon="list"
        type="primary-text"
        only-icon
        size="small"
      />
      <BaseButton
        :label="t('Session overview')"
        :route="overview"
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
      <p class="font-semibold">{{ data.title }}</p>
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
        :text-for-empty="t('No course for this session')"
        @page="onPage"
        @sort="onSort"
      >
        <Column
          v-if="!data.readOnly"
          selection-mode="multiple"
          header-style="width: 3rem"
        />
        <Column
          field="title"
          :header="t('Course title')"
          sortable
        >
          <template #body="{ data: course }"
            ><BaseAppLink
              class="table-link"
              :url="course.homeUrl"
              >{{ course.title }}</BaseAppLink
            ></template
          >
        </Column>
        <Column
          field="nbrUsers"
          :header="t('Users')"
          sortable
        >
          <template #body="{ data: course }"
            ><BaseAppLink
              class="table-link"
              :to="usersRoute(course.id)"
              >{{ course.nbrUsers }}</BaseAppLink
            ></template
          >
        </Column>
        <Column
          field="room"
          :header="t('Room')"
        />
        <Column :header="t('Detail')">
          <template #body="{ data: course }">
            <div class="flex flex-wrap justify-end gap-1">
              <BaseButton
                :label="t('Course')"
                :to-url="course.homeUrl"
                icon="home"
                type="primary-text"
                only-icon
                size="small"
              />
              <BaseButton
                :label="t('Users')"
                :route="usersRoute(course.id)"
                icon="account-group"
                type="primary-text"
                only-icon
                size="small"
              />
              <BaseButton
                :label="t('Edit')"
                :route="editRoute(course.id)"
                icon="pencil"
                type="secondary-text"
                only-icon
                size="small"
              />
              <BaseButton
                v-if="!data.readOnly"
                :label="t('Delete')"
                icon="delete"
                type="danger-text"
                only-icon
                size="small"
                :disabled="loading || saving || uncertain"
                @click="confirmRemove([course])"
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
          :label="t('Unsubscribe selected courses from this session')"
          icon="delete"
          type="danger"
          :disabled="!selected.length || loading || saving || uncertain"
          @click="confirmRemove(selected)"
        />
      </div>
    </template>
  </div>
</template>
