<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="t(labels[status])"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        :route="{ name: 'AdminCourseList' }"
        icon="back"
        only-icon
        size="small"
        type="tertiary-alternative-text"
      />
    </SectionHeader>
    <Message
      v-if="enabled === false"
      severity="warn"
      :closable="false"
    >
      {{ disabledMessage }}
      <a
        class="text-primary underline"
        href="/admin/settings/search_settings?keyword=course_validation"
        >{{ t("Courses validation") }}</a
      >
    </Message>
    <Message
      v-if="failed"
      severity="error"
      :closable="false"
      >{{ t("An error occurred") }}</Message
    >
    <template v-if="enabled">
      <BaseRouteTabs
        :tabs="tabs"
        :selected-tab="status"
      />
      <form
        class="flex flex-wrap items-center gap-2"
        @submit.prevent="search"
      >
        <div class="w-full max-w-md">
          <BaseInputText
            id="course-request-keyword"
            v-model="keyword"
            name="keyword"
            :label="t('Keyword')"
            :disabled="loading || busy"
          />
        </div>
        <BaseButton
          :label="t('Search')"
          icon="search"
          type="primary"
          is-submit
          :disabled="loading || busy"
        />
        <BaseButton
          v-if="keyword || activeKeyword"
          :label="t('Clear')"
          icon="close"
          type="tertiary-alternative"
          :disabled="loading || busy"
          @click="clearSearch"
        />
      </form>
      <BaseTable
        v-model:selected-items="selected"
        v-model:rows="rows"
        v-model:sort-field="sortField"
        v-model:sort-order="sortOrder"
        :first="first"
        :values="items"
        :total-items="total"
        :is-loading="loading || busy"
        :text-for-empty="t('No results found')"
        data-key="id"
        lazy
        @page="onPage"
        @sort="onSort"
      >
        <Column
          v-if="canDelete"
          selection-mode="multiple"
        />
        <Column
          field="code"
          :header="t('Course code')"
          sortable
        />
        <Column
          field="title"
          :header="t('Title')"
          sortable
        >
          <template #body="{ data }">
            <BaseAppLink
              :to="{ name: 'AdminCourseRequestEdit', params: { id: data.id } }"
              class="text-primary"
              >{{ data.title }}</BaseAppLink
            >
          </template>
        </Column>
        <Column
          field="category"
          :header="t('Category')"
          sortable
        />
        <Column
          field="trainer"
          :header="t('Trainer')"
          sortable
        >
          <template #body="{ data }">
            <BaseAppLink
              :url="`/main/admin/user_information.php?user_id=${data.userId}`"
              class="text-primary"
              >{{ data.trainer || "–" }}</BaseAppLink
            >
          </template>
        </Column>
        <Column
          field="date"
          :header="t('Request date')"
          sortable
        />
        <Column :header="t('Actions')">
          <template #body="{ data }">
            <div class="flex flex-wrap justify-end gap-1">
              <BaseButton
                :label="t('Edit')"
                :route="{ name: 'AdminCourseRequestEdit', params: { id: data.id } }"
                icon="pencil"
                only-icon
                size="small"
                type="secondary-text"
                :disabled="busy"
              />
              <BaseButton
                v-if="status !== 1"
                :label="t('Accept this course')"
                icon="check"
                only-icon
                size="small"
                type="success-text"
                :disabled="busy"
                @click="confirmAction('accept', [data])"
              />
              <BaseButton
                v-if="status === 0"
                :label="t('Reject this course request')"
                icon="close"
                only-icon
                size="small"
                type="danger-text"
                :disabled="busy"
                @click="confirmAction('reject', [data])"
              />
              <BaseButton
                v-if="status !== 1 && data.info === 0"
                :label="t('Ask for additional information')"
                icon="information"
                only-icon
                size="small"
                type="primary-text"
                :disabled="busy"
                @click="confirmAction('info', [data])"
              />
              <BaseButton
                v-if="canDelete"
                :label="t('Delete this course request')"
                icon="delete"
                only-icon
                size="small"
                type="danger-text"
                :disabled="busy"
                @click="confirmAction('delete', [data])"
              />
            </div>
          </template>
        </Column>
      </BaseTable>
      <div
        v-if="canDelete"
        class="flex justify-end"
      >
        <BaseButton
          :label="t('Delete selected course request(s)')"
          icon="delete"
          type="danger"
          :disabled="!selected.length || busy || loading"
          @click="confirmAction('delete', selected)"
        />
      </div>
    </template>
  </div>
</template>

<script setup>
import { computed, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseRouteTabs from "../../components/basecomponents/BaseRouteTabs.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import { useNotification } from "../../composables/notification"
import baseService from "../../services/baseService"

const props = defineProps({ status: { type: Number, required: true } })
const { t } = useI18n()
const route = useRoute()
const { requireConfirmation } = useConfirmation()
const { showSuccessNotification, showErrorNotification } = useNotification()
const context = { cid: 0, sid: 0, gid: 0 }
const requestConfig = { skipCourseContext: true }
const labels = ["Review incoming course requests", "Accepted course requests", "Rejected course requests"]
const names = ["AdminCourseRequestsPending", "AdminCourseRequestsAccepted", "AdminCourseRequestsRejected"]
const actions = {
  accept: "Accept this course",
  reject: "Reject this course request",
  info: "Ask for additional information",
  delete: "Delete selected course request(s)",
}
const disabledMessage = computed(() =>
  t(
    'The "Course validation" feature is not enabled at the moment. In order to use this feature, please, enable it by using the  %s setting.',
  ).replace("%s", t("Courses validation")),
)
const enabled = ref(null)
const failed = ref(false)
const loading = ref(false)
const busy = ref(false)
const items = ref([])
const counts = ref([0, 0, 0])
const total = ref(0)
const canDelete = ref(false)
const selected = ref([])
const keyword = ref("")
const activeKeyword = ref("")
const first = ref(0)
const rows = ref(20)
const sortField = ref("date")
const sortOrder = ref(-1)
const tabs = computed(() =>
  labels.map((label, i) => ({ title: `${t(label)} (${counts.value[i]})`, to: { name: names[i] } })),
)
let loadSequence = 0

async function load() {
  const sequence = ++loadSequence
  loading.value = true
  failed.value = false
  selected.value = []
  try {
    const result = await baseService.get(
      "/admin/course-request-data",
      {
        ...context,
        status: props.status,
        keyword: activeKeyword.value,
        sort: sortField.value,
        direction: sortOrder.value === 1 ? "asc" : "desc",
        limit: rows.value,
        page: Math.floor(first.value / rows.value) + 1,
      },
      requestConfig,
    )
    if (sequence !== loadSequence) return
    enabled.value = result.enabled
    items.value = result.items || []
    total.value = result.total || 0
    counts.value = result.counts || [0, 0, 0]
    canDelete.value = Boolean(result.canDelete)
    first.value = ((result.page || 1) - 1) * rows.value
  } catch (error) {
    if (sequence !== loadSequence) return
    failed.value = true
    items.value = []
    total.value = 0
    showErrorNotification(error)
  } finally {
    if (sequence === loadSequence) loading.value = false
  }
}

function search() {
  activeKeyword.value = keyword.value.trim()
  first.value = 0
  load()
}
function clearSearch() {
  keyword.value = ""
  search()
}
function onPage(event) {
  rows.value = Math.min(100, Math.max(1, event.rows))
  first.value = event.first
  load()
}
function onSort(event) {
  sortField.value = event.sortField || "date"
  sortOrder.value = event.sortOrder === 1 ? 1 : -1
  first.value = 0
  load()
}
function confirmAction(action, records) {
  if (busy.value || loading.value || !records.length) return
  const ids = records.map((item) => item.id)
  const expectedStatus = props.status
  const label = action === "delete" && ids.length === 1 ? "Delete this course request" : actions[action]
  requireConfirmation({
    message: `${t(label)}: ${records.map((item) => item.code).join(", ")}?`,
    accept: () => perform(action, ids, expectedStatus),
  })
}
async function perform(action, ids, status) {
  if (busy.value) return
  busy.value = true
  const payload = new URLSearchParams({ action, status: String(status) })
  ids.forEach((id) => payload.append("ids[]", String(id)))
  try {
    const result = await baseService.post(
      "/admin/course-request-data/action",
      payload,
      {},
      { ...requestConfig, params: context },
    )
    showSuccessNotification(result.message)
  } catch (error) {
    showErrorNotification(error)
  } finally {
    // An error may have occurred after a course was created or an email was sent.
    // Always reload persisted state; never automatically retry a mutation.
    await load()
    busy.value = false
  }
}
watch(
  () => props.status,
  () => {
    keyword.value = typeof route.query.keyword === "string" ? route.query.keyword.slice(0, 250) : ""
    activeKeyword.value = keyword.value
    sortField.value = ["code", "title", "category", "trainer", "date"].includes(route.query.sort)
      ? route.query.sort
      : "date"
    sortOrder.value = route.query.direction === "asc" ? 1 : -1
    const page = Number(route.query.page)
    first.value = Number.isSafeInteger(page) && page > 0 ? (page - 1) * rows.value : 0
    items.value = []
    load()
  },
  { immediate: true },
)
</script>
