<script setup>
import { computed, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import baseService from "../../services/baseService"
import { useConfirmation } from "../../composables/useConfirmation"

const props = defineProps({ kind: { type: String, required: true } })
const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const promotion = computed(() => props.kind === "promotions")
const prefix = computed(() => (promotion.value ? "AdminPromotion" : "AdminCareer"))
const endpoint = computed(() => `/admin/career-management-data/${props.kind}`)
const rows = ref([])
const total = ref(0)
const page = ref(1)
const pageSize = ref(20)
const sort = ref("title")
const order = ref(1)
const keyword = ref("")
const appliedKeyword = ref("")
const loading = ref(false)
const canDiagram = ref(false)
const canManage = ref(false)
const canReadAdminDiagram = ref(false)
const error = ref("")
const notice = ref("")
const mutating = ref(false)
let sequence = 0

async function load(targetPage = 1) {
  const current = ++sequence
  loading.value = true
  error.value = ""
  try {
    const response = await baseService.get(
      endpoint.value,
      {
        cid: 0,
        sid: 0,
        gid: 0,
        q: appliedKeyword.value,
        page: targetPage,
        limit: pageSize.value,
        sort: sort.value,
        order: order.value === -1 ? "DESC" : "ASC",
      },
      { skipCourseContext: true },
    )
    if (sequence !== current) return
    rows.value = response.items
    total.value = response.total
    canDiagram.value = response.canDiagram === true
    canManage.value = response.canManage === true
    canReadAdminDiagram.value = response.canReadAdminDiagram === true
    page.value = targetPage
  } catch (exception) {
    if (sequence !== current) return
    rows.value = []
    total.value = 0
    canManage.value = false
    canDiagram.value = false
    canReadAdminDiagram.value = false
    error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    if (sequence === current) loading.value = false
  }
}
async function confirmStructure(item, action) {
  if (mutating.value || loading.value) return
  const url = `${endpoint.value}/structure/${item.id}`
  const kind = props.kind
  mutating.value = true
  error.value = ""
  notice.value = ""
  try {
    const state = await baseService.get(url, { cid: 0, sid: 0, gid: 0 }, { skipCourseContext: true })
    if (kind !== props.kind) {
      mutating.value = false
      return
    }
    const message =
      action === "copy"
        ? t("Copy this item and its academic structure? Learners, results and session-specific content are not copied.")
        : promotion.value
          ? t("Delete this promotion? Its sessions will be detached, not deleted.")
          : t("Delete this career and its extra field values? Related promotions must be removed first.")
    mutating.value = false
    requireConfirmation({
      message: `${state.title} — ${message}`,
      accept: () => changeStructure(url, action, state.revision, kind),
    })
  } catch (exception) {
    error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
    mutating.value = false
  }
}
async function changeStructure(url, action, revision, kind) {
  if (mutating.value || kind !== props.kind) return
  mutating.value = true
  try {
    await baseService.post(
      `${url}/${action}`,
      { revision },
      {},
      {
        skipCourseContext: true,
        params: { cid: 0, sid: 0, gid: 0 },
      },
    )
    if (kind === props.kind) {
      await load(1)
      notice.value = t(action === "copy" ? "Item copied" : "Item deleted")
    }
  } catch (exception) {
    if (kind === props.kind) {
      error.value = t(exception?.response?.data?.error || "Check the list before retrying this operation.")
    }
  } finally {
    mutating.value = false
  }
}
function search() {
  appliedKeyword.value = keyword.value.trim()
  load(1)
}
function onPage(event) {
  pageSize.value = Math.min(event.rows, 100)
  load(event.rows > 100 ? 1 : event.page + 1)
}
function onSort(event) {
  sort.value = event.sortField || "title"
  order.value = event.sortOrder || 1
  load(1)
}
watch(
  () => props.kind,
  () => {
    rows.value = []
    total.value = 0
    sort.value = "title"
    order.value = 1
    keyword.value = ""
    appliedKeyword.value = ""
    canDiagram.value = false
    canManage.value = false
    canReadAdminDiagram.value = false
    notice.value = ""
    load(1)
  },
  { immediate: true },
)
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="t(promotion ? 'Promotions' : 'Careers')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        :route="{ name: 'AdminCareerDashboard' }"
        icon="back"
        type="tertiary-alternative-text"
        only-icon
        size="small"
      />
      <BaseButton
        v-if="canManage"
        :label="t('Add')"
        :route="{ name: `${prefix}Add` }"
        icon="plus"
        type="success"
        only-icon
        size="small"
      />
      <BaseButton
        v-if="canManage"
        :label="t(promotion ? 'Careers' : 'Promotions')"
        :route="{ name: promotion ? 'AdminCareerList' : 'AdminPromotionList' }"
        :icon="promotion ? 'list' : 'promotion'"
        type="primary-text"
        only-icon
        size="small"
      />
      <BaseButton
        v-if="promotion && canManage"
        :label="t('Add a training session')"
        :route="{ name: 'AdminSessionAdd' }"
        icon="sessions"
        type="success"
        only-icon
        size="small"
      />
    </SectionHeader>
    <form
      class="flex w-full max-w-xl items-start gap-2"
      @submit.prevent="search"
    >
      <div class="min-w-0 flex-1">
        <BaseInputText
          id="career-search"
          v-model="keyword"
          name="q"
          :label="t('Search')"
          maxlength="150"
        />
      </div>
      <BaseButton
        :label="t('Search')"
        icon="search"
        is-submit
        :disabled="loading"
      />
    </form>
    <Message
      v-if="error"
      severity="error"
      :closable="false"
      >{{ error }}</Message
    >
    <Message
      v-if="notice"
      severity="success"
      :closable="false"
      >{{ notice }}</Message
    >
    <BaseTable
      :values="rows"
      :total-items="total"
      :is-loading="loading"
      v-model:rows="pageSize"
      :first="(page - 1) * pageSize"
      v-model:sortField="sort"
      v-model:sortOrder="order"
      data-key="id"
      lazy
      @page="onPage"
      @sort="onSort"
    >
      <Column
        field="title"
        :header="t('Name')"
        sortable
      />
      <Column
        v-if="promotion"
        field="careerTitle"
        :header="t('Career')"
        sortable
      />
      <Column
        field="description"
        :header="t('Description')"
      >
        <template #body="{ data }"
          ><span class="break-words">{{ data.description }}</span></template
        >
      </Column>
      <Column
        field="status"
        :header="t('Status')"
        sortable
      >
        <template #body="{ data }">
          <span :class="data.status === 1 ? 'text-green-700' : 'text-gray-50'">{{
            t(data.status === 1 ? (promotion ? "Active" : "Unarchived") : promotion ? "Inactive" : "Archived")
          }}</span>
        </template>
      </Column>
      <Column :header="t('Actions')">
        <template #body="{ data }">
          <div class="flex flex-wrap gap-1">
            <BaseButton
              v-if="canManage"
              :label="t('Edit')"
              :route="{ name: `${prefix}Edit`, params: { id: data.id } }"
              icon="pencil"
              type="secondary-text"
              only-icon
              size="small"
            />
            <BaseButton
              v-if="canDiagram && (canReadAdminDiagram || data.personalDiagramId)"
              :label="t('Diagram')"
              :route="
                canReadAdminDiagram
                  ? { name: 'AdminCareerDiagram', params: { id: data.id } }
                  : { name: 'GlobalReportingCareerDiagram', query: { career_id: data.personalDiagramId } }
              "
              icon="eye-on"
              type="primary-text"
              only-icon
              size="small"
            />
            <BaseButton
              v-if="canManage"
              :label="t(promotion ? 'Subscribe sessions to promotions' : 'Settings')"
              :route="{ name: `${prefix}Operations`, params: { id: data.id } }"
              :icon="promotion ? 'sessions' : 'settings'"
              type="secondary-text"
              only-icon
              size="small"
            />
            <BaseButton
              v-if="canManage"
              :label="t('Copy')"
              icon="copy"
              type="primary-text"
              only-icon
              size="small"
              :disabled="mutating || loading"
              @click="confirmStructure(data, 'copy')"
            />
            <BaseButton
              v-if="canManage"
              :label="t('Delete')"
              icon="delete"
              type="danger-text"
              only-icon
              size="small"
              :disabled="mutating || loading"
              @click="confirmStructure(data, 'delete')"
            />
          </div>
        </template>
      </Column>
    </BaseTable>
  </div>
</template>
