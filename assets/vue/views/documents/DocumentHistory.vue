<template>
  <SectionHeader :title="documentId && title ? `${t('Version history')}: ${title}` : t('Version history')">
    <BaseButton
      :label="t('Back')"
      icon="back"
      only-icon
      type="tertiary-alternative-text"
      @click="goBack"
    />
  </SectionHeader>

  <p class="mb-4 text-body-2 text-gray-50">
    {{ t("Only HTML documents keep versions, from their first change on.") }}
  </p>

  <DocumentVersions
    v-if="documentId"
    :context="context"
    :document-id="documentId"
    @loaded="title = $event.title"
  />

  <BaseTable
    v-else
    v-model:expanded-rows="expandedRows"
    v-model:rows="itemsPerPage"
    :is-loading="isLoading"
    :text-for-empty="t('No data available')"
    :total-items="totalItems"
    :values="items"
    data-key="id"
    lazy
    @page="onPage"
  >
    <Column
      class="w-12"
      expander
    />
    <Column :header="t('Title')">
      <template #body="{ data }">
        <button
          class="text-start font-semibold hover:underline"
          type="button"
          @click="toggle(data.id)"
        >
          {{ data.title }}
        </button>
      </template>
    </Column>
    <Column
      :header="t('Versions')"
      field="versions"
    />
    <Column :header="t('User')">
      <template #body="{ data }">{{ data.author || "-" }}</template>
    </Column>
    <Column :header="t('Last update')">
      <template #body="{ data }">{{ abbreviatedDatetime(data.updatedAt) }}</template>
    </Column>
    <template #expansion="{ data }">
      <div class="rounded border border-gray-25 bg-white p-2 ms-8">
        <DocumentVersions
          :context="context"
          :document-id="data.id"
          @restored="load"
        />
      </div>
    </template>
  </BaseTable>
</template>

<script setup>
import { computed, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import DocumentVersions from "../../components/documents/DocumentVersions.vue"
import { useFormatDate } from "../../composables/formatDate"
import { useNotification } from "../../composables/notification"
import documentHistoryService from "../../services/documentHistoryService"
import { getCourseContext } from "../../utils/courseContext"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { showErrorNotification } = useNotification()
const { abbreviatedDatetime } = useFormatDate()

const { cid, sid, gid } = getCourseContext()
const context = { cid, sid, gid }

/** Set when the page is opened from one document: only its versions are shown. */
const documentId = computed(() => Number(route.query.documentId || 0))
const title = ref("")
const items = ref([])
const totalItems = ref(0)
const page = ref(1)
const itemsPerPage = ref()
const isLoading = ref(false)
const expandedRows = ref({})

async function load() {
  isLoading.value = true
  try {
    const data = await documentHistoryService.documents(context, {
      page: page.value,
      itemsPerPage: Math.min(100, itemsPerPage.value || 20),
    })
    items.value = data.items
    totalItems.value = data.totalItems
  } catch {
    showErrorNotification(t("An error occurred"))
  } finally {
    isLoading.value = false
  }
}

function onPage(event) {
  page.value = event.page + 1
  itemsPerPage.value = event.rows
  expandedRows.value = {}
  load()
}

function toggle(id) {
  const rows = { ...expandedRows.value }
  if (rows[id]) {
    delete rows[id]
  } else {
    rows[id] = true
  }
  expandedRows.value = rows
}

function goBack() {
  router.push({ name: "DocumentsList", params: { node: route.params.node }, query: context })
}

watch(
  documentId,
  (id) => {
    if (!id) {
      load()
    }
  },
  { immediate: true },
)
</script>
