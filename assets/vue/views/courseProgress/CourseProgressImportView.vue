<template>
  <section class="space-y-6">
    <SectionHeader :title="t('Import course progress')">
      <BaseButton
        icon="back"
        :label="t('Back')"
        only-icon
        type="tertiary-alternative-text"
        :route="listRoute"
      />
    </SectionHeader>

    <div
      v-if="isLoading"
      class="py-6 text-center text-gray-90"
      role="status"
    >
      {{ t("Loading...") }}
    </div>

    <BaseMessage
      v-else-if="loadErrorMessage"
      type="danger"
    >
      {{ loadErrorMessage }}
    </BaseMessage>

    <form
      v-else
      class="space-y-6"
      novalidate
      @submit.prevent="importCourseProgress"
    >
      <div class="space-y-5">
        <BaseFileUpload
          :key="fileInputKey"
          accept=".csv,text/csv"
          :error-text="t('Please fill all required fields')"
          :is-invalid="fileMissing"
          :label="t('Select file')"
          name="course_progress_file"
          @fileSelected="selectFile"
        />

        <BaseCheckbox
          id="course_progress_replace"
          v-model="replaceCurrentProgress"
          :label="t('Delete all course progress')"
          name="replace"
        />
      </div>

      <div class="flex flex-wrap justify-end gap-2">
        <BaseButton
          icon="close"
          :label="t('Cancel')"
          type="tertiary-alternative"
          :route="listRoute"
        />
        <BaseButton
          icon="import"
          :is-loading="isImporting"
          :label="t('Import')"
          name="import_course_progress"
          type="success"
          is-submit
        />
      </div>
    </form>
  </section>
</template>

<script setup>
import { computed, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseFileUpload from "../../components/basecomponents/BaseFileUpload.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import courseProgressService from "../../services/courseProgressService"
import { usePlatformConfig } from "../../store/platformConfig"
import { useStudentViewRefresh } from "../../composables/useStudentViewRefresh"
import { useNotification } from "../../composables/notification"

const { t } = useI18n()
const { showErrorNotification } = useNotification()
const route = useRoute()
const router = useRouter()
const platformConfigStore = usePlatformConfig()

const isLoading = ref(false)
const isImporting = ref(false)
const loadErrorMessage = ref("")
const selectedFile = ref(null)
const fileMissing = ref(false)
const replaceCurrentProgress = ref(false)
const canManage = ref(false)
const fileInputKey = ref(0)

const listRoute = computed(() => ({
  name: "CourseProgressList",
  params: { node: route.params.node },
  query: getContextParams(),
}))

function getQueryValue(value) {
  return Array.isArray(value) ? value[0] : value
}

function getContextParams() {
  const params = {
    cid: getQueryValue(route.query.cid),
  }
  const sid = Number(getQueryValue(route.query.sid) || 0)
  const gid = Number(getQueryValue(route.query.gid) || 0)

  if (sid > 0) {
    params.sid = sid
  }

  if (gid > 0) {
    params.gid = gid
  }


  return params
}

function selectFile(file) {
  selectedFile.value = file
  fileMissing.value = false
}

async function loadImportForm() {
  isLoading.value = true
  loadErrorMessage.value = ""

  try {
    const response = await courseProgressService.getList(getContextParams())

    if (!response.canManage || platformConfigStore.isStudentViewActive) {
      loadErrorMessage.value = t("Access denied")
      canManage.value = false

      return
    }

    canManage.value = true
  } catch (error) {
    console.error("Error loading course progress import form", error)
    loadErrorMessage.value =
      error?.response?.data?.detail || error?.response?.data?.["hydra:description"] || t("An error occurred")
  } finally {
    isLoading.value = false
  }
}

async function importCourseProgress() {
  if (isImporting.value) {
    return
  }

  if (!(selectedFile.value instanceof File) || !canManage.value) {
    fileMissing.value = true

    return
  }

  isImporting.value = true

  try {
    await courseProgressService.importCsv(selectedFile.value, replaceCurrentProgress.value, getContextParams())

    await router.push({
      ...listRoute.value,
      query: {
        ...listRoute.value.query,
        imported: 1,
      },
    })
  } catch (error) {
    console.error("Error importing course progress", error)
    showErrorNotification(
      error?.response?.data?.detail || error?.response?.data?.["hydra:description"] || t("An error occurred"),
    )
  } finally {
    isImporting.value = false
  }
}

onMounted(loadImportForm)

useStudentViewRefresh(loadImportForm, {
  before: () => {
    selectedFile.value = null
    replaceCurrentProgress.value = false
    fileInputKey.value += 1
  },
})
</script>
