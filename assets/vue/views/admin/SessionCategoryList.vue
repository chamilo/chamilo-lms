<script setup>
import { computed, onMounted, ref } from "vue"
import { useRoute } from "vue-router"
import { useI18n } from "vue-i18n"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const { t } = useI18n()
const route = useRoute()
const { requireConfirmation } = useConfirmation()
const endpoint = "/admin/session-category-data"
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const items = ref([])
const selected = ref([])
const total = ref(0)
const page = ref(
  typeof route.query.page === "string" && /^\d+$/.test(route.query.page)
    ? Math.max(1, Math.min(100000, Number(route.query.page)))
    : 1,
)
const pageSize = ref(20)
const sortField = ref(
  ["title", "nbr_session", "date_start", "date_end"].includes(route.query.sort) ? route.query.sort : "title",
)
const sortOrder = ref(route.query.order === "DESC" ? -1 : 1)
const keyword = ref(typeof route.query.keyword === "string" ? route.query.keyword.slice(0, 150) : "")
const appliedKeyword = ref(keyword.value)
const loading = ref(false)
const saving = ref(false)
const error = ref("")
const success = ref(false)
const mode = ref("only")
const deleteOptions = computed(() => [
  { value: "only", label: t("Delete only the selected categories without sessions") },
  { value: "cascade", label: t("Delete the selected categories and their sessions") },
])
let sequence = 0
const canDelete = computed(() => selected.value.length > 0 && selected.value.every((row) => row.canDelete))

async function load(targetPage = 1) {
  const current = ++sequence
  loading.value = true
  error.value = ""
  selected.value = []
  try {
    const response = await baseService.get(
      endpoint,
      {
        ...context,
        q: appliedKeyword.value,
        page: targetPage,
        limit: pageSize.value,
        sort: sortField.value,
        order: sortOrder.value === -1 ? "DESC" : "ASC",
      },
      config,
    )
    if (current !== sequence) return
    if (!Array.isArray(response.items)) throw new Error("Invalid session category response")
    items.value = response.items
    total.value = response.total
    page.value = targetPage
  } catch (exception) {
    if (current === sequence) {
      items.value = []
      total.value = 0
      error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
    }
  } finally {
    if (current === sequence) loading.value = false
  }
}
function search() {
  appliedKeyword.value = keyword.value.trim()
  success.value = false
  load(1)
}
function onPage(event) {
  if (saving.value) return
  pageSize.value = Math.min(event.rows, 100)
  load(event.rows > 100 ? 1 : event.page + 1)
}
function onSort(event) {
  if (saving.value) return
  sortField.value = event.sortField || "title"
  sortOrder.value = event.sortOrder || 1
  load(1)
}
function confirmDelete(rows, cascade) {
  if (loading.value || saving.value || !rows.length || rows.some((row) => !row.canDelete)) return
  const current = sequence
  const payload = {
    ids: rows.map((row) => row.id),
    deleteSessions: cascade,
    revisions: Object.fromEntries(rows.map((row) => [row.id, row.revision])),
  }
  requireConfirmation({
    title: t("Delete"),
    message: t(
      cascade
        ? "Delete the selected categories and all their sessions? Session data will be permanently deleted."
        : "Delete only the selected categories without sessions",
    ),
    accept: () => {
      if (sequence === current) remove(payload)
    },
  })
}
async function remove(payload) {
  if (loading.value || saving.value) return
  saving.value = true
  error.value = ""
  success.value = false
  try {
    await baseService.post(`${endpoint}/delete`, payload, {}, { ...config, params: context })
    await load(1)
    success.value = true
  } catch (exception) {
    const message = t(exception?.response?.data?.error || "An error occurred. Please try again.")
    await load(1)
    error.value = message
  } finally {
    saving.value = false
  }
}
onMounted(() => load(page.value))
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="t('Sessions categories list')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Add category')"
        :route="{ name: 'AdminSessionCategoryAdd' }"
        icon="plus"
        type="success"
        only-icon
        size="small"
      />
      <BaseButton
        :label="t('Subscription sessions in the category')"
        :route="{ name: 'AdminSessionCategoryAssign' }"
        icon="folder-move"
        type="secondary-text"
        only-icon
        size="small"
      />
      <BaseButton
        :label="t('Training sessions list')"
        :route="{ name: 'AdminSessionList' }"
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
      >{{ t("The selected categories have been deleted") }}</Message
    >
    <form
      class="flex items-center gap-3"
      @submit.prevent="search"
    >
      <div class="w-full max-w-md">
        <BaseInputText
          id="session-category-search"
          v-model="keyword"
          name="keyword"
          :label="t('Search')"
          maxlength="150"
          :disabled="saving"
        />
      </div>
      <BaseButton
        :label="t('Search')"
        icon="search"
        is-submit
        :disabled="loading || saving"
      />
    </form>
    <div :inert="saving">
      <BaseTable
        v-model:rows="pageSize"
        v-model:selectedItems="selected"
        v-model:sortField="sortField"
        v-model:sortOrder="sortOrder"
        :first="(page - 1) * pageSize"
        :is-loading="loading"
        :lazy="true"
        :values="items"
        :total-items="total"
        data-key="id"
        :text-for-empty="t('No data available')"
        @page="onPage"
        @sort="onSort"
      >
        <Column
          selection-mode="multiple"
          header-style="width: 3rem"
        />
        <Column
          :header="t('Category name')"
          field="title"
          sortable
        />
        <Column
          :header="t('Number sessions')"
          field="nbr_session"
          sortable
        >
          <template #body="{ data }">
            <RouterLink
              class="text-primary hover:underline"
              :to="{ name: 'AdminSessionList', query: { id_category: String(data.id) } }"
              >{{ data.nbr_session }}</RouterLink
            >
          </template>
        </Column>
        <Column
          :header="t('Start date')"
          field="date_start"
          sortable
          ><template #body="{ data }">{{ data.date_start || "—" }}</template></Column
        >
        <Column
          :header="t('End date')"
          field="date_end"
          sortable
          ><template #body="{ data }">{{ data.date_end || "—" }}</template></Column
        >
        <Column :header="t('Detail')">
          <template #body="{ data }">
            <div class="flex gap-1">
              <BaseButton
                :label="t('Edit')"
                :route="{ name: 'AdminSessionCategoryEdit', params: { id: data.id } }"
                icon="pencil"
                type="secondary-text"
                only-icon
                size="small"
              />
              <BaseButton
                :label="t('Subscription sessions in the category')"
                :route="{ name: 'AdminSessionCategoryAssign', query: { id_category: String(data.id) } }"
                icon="chevron-right"
                type="primary-text"
                only-icon
                size="small"
              />
              <BaseButton
                :label="t('Delete')"
                icon="delete"
                type="danger-text"
                only-icon
                size="small"
                :disabled="!data.canDelete || loading || saving"
                @click="confirmDelete([data], false)"
              />
            </div>
          </template>
        </Column>
      </BaseTable>
    </div>
    <div class="flex flex-wrap items-center gap-3">
      <BaseSelect
        id="category-delete-mode"
        v-model="mode"
        name="category_delete_mode"
        :label="t('Delete')"
        :options="deleteOptions"
        :disabled="saving"
        class="w-full max-w-xl"
      />
      <BaseButton
        :label="t('Validate')"
        icon="delete"
        type="danger"
        :disabled="!canDelete || loading || saving"
        :is-loading="saving"
        @click="confirmDelete(selected, mode === 'cascade')"
      />
    </div>
    <Message
      v-if="selected.some((row) => !row.canDelete)"
      severity="warn"
      :closable="false"
      >{{ t("You are not allowed to see this page.") }}</Message
    >
  </div>
</template>
