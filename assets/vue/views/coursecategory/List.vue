<template>
  <div class="flex flex-col gap-8">
    <SectionHeader
      :title="t('Course categories')"
      :show-student-view-button="false"
    >
      <div class="flex flex-wrap justify-end gap-2">
        <BaseButton
          :label="t('Back')"
          icon="back"
          only-icon
          size="small"
          type="tertiary-alternative-text"
          :route="data?.parent ? listRoute(data.parent.parentId) : { name: 'AdminCoursesSection' }"
        />
        <BaseButton
          v-if="data?.canCreate"
          :label="t('Add category')"
          icon="folder-plus"
          type="success"
          :route="{ name: 'CourseCategoryCreate', query: parentId ? { parent: parentId } : {} }"
        />
      </div>
    </SectionHeader>
    <Message
      v-if="error"
      severity="error"
      :closable="false"
      >{{ error }}</Message
    >
    <h3
      v-if="data?.parent"
      class="text-lg font-semibold"
    >
      {{ data.parent.title }} ({{ data.parent.code }})
    </h3>
    <BaseTable
      :values="data?.items || []"
      :total-items="data?.items.length || 0"
      :is-loading="loading"
      data-key="id"
      :text-for-empty="t('There are no categories here')"
    >
      <Column :header="t('Category')">
        <template #body="{ data: row }">
          <router-link
            class="inline-flex items-center gap-2"
            :to="listRoute(row.id)"
          >
            <BaseIcon
              icon="folder-generic"
              size="small"
            />
            {{ row.title }} ({{ row.code }})
          </router-link>
        </template>
      </Column>
      <Column
        field="childrenCount"
        :header="t('Sub-categories')"
      />
      <Column
        field="coursesCount"
        :header="t('Courses')"
      />
      <Column :header="t('Actions')">
        <template #body="{ data: row }">
          <div
            v-if="row.canEdit"
            class="flex flex-wrap gap-1"
          >
            <BaseButton
              :label="t('Edit')"
              icon="pencil"
              only-icon
              size="small"
              type="secondary-text"
              :route="{ name: 'CourseCategoryUpdate', params: { id: row.id } }"
            />
            <BaseButton
              :label="t('Move up')"
              icon="arrow-up"
              only-icon
              size="small"
              type="primary-text"
              :disabled="busy || !row.canMoveUp"
              @click="act('move', row.id, { direction: 'up' })"
            />
            <BaseButton
              :label="t('Move down')"
              icon="arrow-down"
              only-icon
              size="small"
              type="primary-text"
              :disabled="busy || !row.canMoveDown"
              @click="act('move', row.id, { direction: 'down' })"
            />
            <BaseButton
              :label="t('CSV export')"
              icon="file-export"
              only-icon
              size="small"
              type="primary-text"
              :disabled="busy"
              @click="exportCourses(row.id)"
            />
            <BaseButton
              v-if="row.canDelete"
              :label="t('Delete')"
              icon="delete"
              only-icon
              size="small"
              type="danger-text"
              :disabled="busy"
              @click="confirmDelete(row.id)"
            />
          </div>
        </template>
      </Column>
    </BaseTable>
  </div>
</template>

<script setup>
import { computed, ref, watch } from "vue"
import { useRoute } from "vue-router"
import { useI18n } from "vue-i18n"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseIcon from "../../components/basecomponents/BaseIcon.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import baseService from "../../services/baseService"
import { useConfirmation } from "../../composables/useConfirmation"
import { useNotification } from "../../composables/notification"

const { t } = useI18n()
const route = useRoute()
const { requireConfirmation } = useConfirmation()
const { showSuccessNotification, showErrorNotification, showWarningNotification } = useNotification()
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const endpoint = "/admin/course-category-data"
const parentId = computed(() => Number(route.params.id || 0))
const data = ref(null)
const loading = ref(false)
const busy = ref(false)
const error = ref("")
let generation = 0

function listRoute(id) {
  return id ? { name: "CourseCategoryShow", params: { id } } : { name: "CourseCategoryList" }
}

function displayError(exception) {
  error.value = exception?.response?.data?.error || t("An error occurred. Please try again.")
  showErrorNotification(exception)
}

async function load() {
  const current = ++generation
  loading.value = true
  error.value = ""
  try {
    const result = await baseService.get(endpoint, { ...context, parent: parentId.value }, config)
    if (current === generation) data.value = result
  } catch (exception) {
    if (current === generation) displayError(exception)
  } finally {
    if (current === generation) loading.value = false
  }
}

watch(
  parentId,
  () => {
    data.value = null
    load()
  },
  { immediate: true },
)

async function act(action, id, payload = {}) {
  if (busy.value) return
  busy.value = true
  error.value = ""
  try {
    await baseService.post(`${endpoint}/${action}/${id}`, payload, {}, { ...config, params: context })
    showSuccessNotification(t("Saved."))
    await load()
  } catch (exception) {
    displayError(exception)
  } finally {
    busy.value = false
  }
}

function confirmDelete(id) {
  requireConfirmation({ message: t("Please confirm your choice"), accept: () => act("delete", id) })
}

async function exportCourses(id) {
  if (busy.value) return
  busy.value = true
  try {
    const response = await fetch(`${endpoint}/export/${id}?cid=0&sid=0&gid=0`, { credentials: "same-origin" })
    if (response.status === 404) {
      showWarningNotification(t("No course found in this category"))
      return
    }
    if (!response.ok || !response.headers.get("Content-Type")?.includes("text/csv"))
      throw new Error("CSV export failed")
    const url = URL.createObjectURL(await response.blob())
    const link = document.createElement("a")
    link.href = url
    link.download = response.headers.get("Content-Disposition")?.match(/filename="([^"]+)"/)?.[1] || "courses.csv"
    link.click()
    URL.revokeObjectURL(url)
  } catch (exception) {
    displayError(exception)
  } finally {
    busy.value = false
  }
}

defineOptions({ name: "CourseCategoryList" })
</script>
