<template>
  <BaseSelect
    v-if="showTool && tools.length > 1"
    id="history-tool"
    v-model="selectedTool"
    :label="t('Tool')"
    :options="toolOptions"
    class="max-w-xs"
    @change="onToolChange"
  />

  <BaseTable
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
      v-if="showTool"
      :header="t('Tool')"
    >
      <template #body="{ data }">{{ toolLabel(data.tool) }}</template>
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
      <div class="ms-8 rounded border border-gray-25 bg-white p-2">
        <ResourceVersions
          :context="{ ...context, gid: data.groupId }"
          :node-id="data.id"
          @restored="load"
        />
      </div>
    </template>
  </BaseTable>
</template>

<script setup>
import { computed, ref } from "vue"
import { useI18n } from "vue-i18n"
import BaseSelect from "../basecomponents/BaseSelect.vue"
import BaseTable from "../basecomponents/BaseTable.vue"
import ResourceVersions from "./ResourceVersions.vue"
import { useFormatDate } from "../../composables/formatDate"
import { useNotification } from "../../composables/notification"
import resourceHistoryService from "../../services/resourceHistoryService"

const ALL_TOOLS = "all"

const props = defineProps({
  /** Course context: cid, sid and gid. */
  context: { type: Object, required: true },
  /** Only the resources of this tool. */
  tool: { type: String, default: "" },
  /** Show the tool of each resource, and let the user choose one. */
  showTool: { type: Boolean, default: false },
  /** Include the resources of the groups of the course. */
  allGroups: { type: Boolean, default: false },
})

const { t } = useI18n()
const { showErrorNotification } = useNotification()
const { abbreviatedDatetime } = useFormatDate()

const items = ref([])
const totalItems = ref(0)
const tools = ref([])
const selectedTool = ref(props.tool || ALL_TOOLS)
const page = ref(1)
const itemsPerPage = ref()
const isLoading = ref(false)
const expandedRows = ref({})

const toolOptions = computed(() => [
  { value: ALL_TOOLS, label: t("All") },
  ...tools.value.map((tool) => ({ value: tool, label: toolLabel(tool) })),
])

function toolLabel(tool) {
  return (
    {
      agenda: t("Agenda"),
      announcement: t("Announcements"),
      assignment: t("Assignments"),
      course_description: t("Course description"),
      document: t("Documents"),
      forum: t("Forums"),
      glossary: t("Glossary"),
      learnpath: t("Learning paths"),
      link: t("Links"),
      quiz: t("Tests"),
    }[tool] ?? tool
  )
}

async function load() {
  isLoading.value = true
  try {
    const data = await resourceHistoryService.resources(props.context, {
      tool: ALL_TOOLS === selectedTool.value ? "" : selectedTool.value,
      allGroups: props.allGroups ? 1 : 0,
      page: page.value,
      itemsPerPage: Math.min(100, itemsPerPage.value || 20),
    })
    items.value = data.items
    totalItems.value = data.totalItems
    tools.value = data.tools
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

function onToolChange() {
  page.value = 1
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

load()
</script>
