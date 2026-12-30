<template>
  <div class="space-y-6 cm-import-backup">
    <MaintenanceSteps
      :current="step"
      :steps="[t('Select source'), t('Options'), t('Select items'), t('Restore')]"
    />

    <BaseMessage
      v-if="error"
      type="danger"
    >
      {{ error }}
    </BaseMessage>
    <BaseMessage
      v-if="notice"
      type="success"
    >
      {{ notice }}
    </BaseMessage>

    <!-- STEP 1: Source -->
    <section
      v-if="step === 1"
      class="grid grid-cols-1 gap-4 lg:grid-cols-2"
    >
      <div>
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Source')"
          size="4"
        />

        <div class="space-y-3">
          <!-- Local archive -->
          <BaseRadioButton
            id="backup_type-local"
            v-model="backupType"
            :label="t('Local file (.zip, .mbz, .tgz, .gz)')"
            name="backup_type"
            value="local"
          />
          <BaseFileUpload
            v-if="backupType === 'local'"
            id="import-backup-file"
            :label="t('Upload file')"
            accept=".zip,.mbz,.tgz,.gz"
            name="backup_file"
            @file-removed="localFile = null"
            @file-selected="localFile = $event"
          />
          <!-- Server archive -->
          <BaseRadioButton
            id="backup_type-server"
            v-model="backupType"
            :label="t('server file')"
            name="backup_type"
            value="server"
          />
          <BaseSelect
            v-if="backupType === 'server'"
            id="import-backup-server"
            v-model="serverFilename"
            :label="t('Backup file')"
            :options="serverOptions"
            name="backup_server"
            :placeholder="t('Select a backup file')"
          />
        </div>
      </div>

      <!-- Import options -->
      <div>
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Import options')"
          size="4"
        />

        <div class="space-y-3">
          <BaseRadioButton
            id="import_option-full_backup"
            v-model="importOption"
            :label="t('Import full backup')"
            name="import_option"
            value="full_backup"
          />
          <BaseRadioButton
            id="import_option-select_items"
            v-model="importOption"
            :label="t('Let me select learning objects')"
            name="import_option"
            value="select_items"
          />

          <div class="mt-4">
            <p class="mb-2 text-body-2 font-semibold text-gray-90">
              {{ t("What should be done with imported files with the same file name as existing files?") }}
            </p>
            <div class="space-y-2">
              <BaseRadioButton
                id="same_file_name_option-1"
                v-model="sameFileNameOption"
                :label="t('Skip same file name')"
                name="same_file_name_option"
                :value="1"
              />
              <BaseRadioButton
                id="same_file_name_option-2"
                v-model="sameFileNameOption"
                :label="t('Rename file (eg file.pdf becomes file_1.pdf)')"
                name="same_file_name_option"
                :value="2"
              />
              <BaseRadioButton
                id="same_file_name_option-3"
                v-model="sameFileNameOption"
                :label="t('Overwrite file')"
                name="same_file_name_option"
                :value="3"
              />
            </div>
          </div>
        </div>
      </div>

      <div class="col-span-full flex justify-end gap-3">
        <BaseButton
          :label="t('Reset')"
          icon="refresh"
          type="tertiary-alternative"
          :disabled="loading"
          @click="resetAll"
        />
        <BaseButton
          :label="t('Continue')"
          icon="arrow-right"
          type="primary"
          :disabled="loading || !canContinueFromStep1"
          @click="nextFromStep1"
        />
      </div>
    </section>

    <!-- STEP 2: Review -->
    <section
      v-if="step === 2"
      class="space-y-4"
    >
      <SectionHeader
        :show-student-view-button="false"
        :title="t('Ready to import')"
        size="3"
      />
      <p class="text-body-2 text-gray-90">
        {{ t("We will restore the backup into this course. You can go back to change options.") }}
      </p>
      <div class="flex justify-between">
        <BaseButton
          :label="t('Back')"
          icon="back"
          type="tertiary-alternative"
          :disabled="loading"
          @click="step = 1"
        />
        <BaseButton
          :label="t('Import backup')"
          icon="import"
          type="success"
          :disabled="loading"
          @click="doRestore"
        />
      </div>
    </section>

    <!-- STEP 3: Tree selection -->
    <section
      v-if="step === 3"
      class="space-y-4"
    >
      <BaseMessage
        v-for="n in notices"
        :key="n"
        type="warning"
      >
        {{ n }}
      </BaseMessage>

      <ResourceSelector
        :groups="tree"
        v-model="selections"
        :title="t('Select resources to import')"
        :emptyText="t('No resources available in this backup.')"
      />

      <div class="flex justify-between">
        <BaseButton
          :label="t('Back')"
          icon="back"
          type="tertiary-alternative"
          :disabled="loading"
          @click="step = 1"
        />
        <BaseButton
          :label="t('Import selection')"
          icon="import"
          type="success"
          :disabled="loading"
          @click="doRestore"
        />
      </div>
    </section>

    <!-- STEP 4: Done -->
    <section v-if="step === 4">
      <SectionHeader
        :show-student-view-button="false"
        :title="t('Import completed')"
        size="3"
      />
    </section>

    <MaintenanceLoader v-if="loading" />
  </div>
</template>

<script setup>
import { ref, onMounted, watch, computed } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import svc from "../../services/courseMaintenance"
import ResourceSelector from "../../components/coursemaintenance/ResourceSelector.vue"
import MaintenanceSteps from "../../components/coursemaintenance/MaintenanceSteps.vue"
import MaintenanceLoader from "../../components/coursemaintenance/MaintenanceLoader.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseFileUpload from "../../components/basecomponents/BaseFileUpload.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import BaseRadioButton from "../../components/basecomponents/BaseRadioButton.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useNotification } from "../../composables/notification"

const { t } = useI18n()
const { showWarningNotification } = useNotification()

// CourseRestorer tool names, shown by the tool the user knows; unknown names are shown as is
const TOOL_LABELS = {
  documents: "Documents",
  announcements: "Announcements",
  attendance: "Attendances",
  course_descriptions: "Course description",
  events: "Agenda",
  forum_category: "Forums",
  forums: "Forums",
  glossary: "Glossary",
  quizzes: "Tests",
  test_category: "Tests",
  links: "Links",
  works: "Assignments",
  surveys: "Surveys",
  learnpath_category: "Learning paths",
  learnpaths: "Learning paths",
  scorm_documents: "Learning paths",
  thematic: "Course progress",
  wiki: "Wiki",
  gradebook: "Assessments",
  course_tools: "Course settings",
  course_illustration: "Course settings",
}

function failedToolLabels(tools) {
  const labels = tools.map((tool) => (TOOL_LABELS[tool] ? t(TOOL_LABELS[tool]) : tool))

  return [...new Set(labels)].join(", ")
}

const route = useRoute()
const router = useRouter()

/* State */
const node = ref(Number(route.params.node || 0))
const step = ref(1)
const loading = ref(false)
const error = ref("")
const notice = ref("")

const backups = ref([])
const backupType = ref("local")
const localFile = ref(null)
const serverFilename = ref("")

const importOption = ref("full_backup")
const sameFileNameOption = ref(2) // rename

const backupId = ref("")
const tree = ref([]) // groups as returned by backend
const notices = ref([])
const selections = ref({}) // { [type]: { [id]: 1 } }

const canContinueFromStep1 = computed(() => {
  if (backupType.value === "local") return !!localFile.value
  if (backupType.value === "server") return !!serverFilename.value
  return false
})

/* Server backups as BaseSelect options ({ label, value }) */
const serverOptions = computed(() => backups.value.map((b) => ({ label: b.label, value: b.file })))

watch(backupType, (v) => {
  if (v === "local") serverFilename.value = ""
  else localFile.value = null
})

/* Lifecycle */
onMounted(bootstrap)
watch(
  () => route.params.node,
  (v) => {
    node.value = Number(v || 0)
    bootstrap()
  },
)

async function bootstrap() {
  error.value = ""
  try {
    loading.value = true
    const data = await svc.getOptions(node.value)
    backups.value = (data.backups || []).map((b) => ({
      file: b.file,
      label: b.label || (b.course_code || "") + " (" + (b.date || "") + ")",
    }))
    importOption.value = data?.defaults?.importOption || "full_backup"
    sameFileNameOption.value =
      typeof data?.defaults?.sameFileNameOption !== "undefined" ? data.defaults.sameFileNameOption : 2
  } catch (e) {
    error.value = e?.response?.data?.error || t("Could not load options.")
  } finally {
    loading.value = false
  }
}

/* Handlers */
function resetAll() {
  backupType.value = "local"
  localFile.value = null
  serverFilename.value = ""
  importOption.value = "full_backup"
  sameFileNameOption.value = 2
  selections.value = {}
  error.value = ""
  notice.value = ""
}

function pushWithQuery(targetPathOrName) {
  if (!targetPathOrName) return
  if (typeof targetPathOrName === "string") {
    if (targetPathOrName.startsWith("http")) {
      window.location.href = targetPathOrName
    } else if (targetPathOrName.startsWith("/")) {
      router.push({ path: targetPathOrName, query: route.query })
    } else {
      router.push({ path: `/${targetPathOrName}`, query: route.query })
    }
  } else {
    router.push({ ...targetPathOrName, query: { ...route.query, ...(targetPathOrName.query || {}) } })
  }
}

async function nextFromStep1() {
  error.value = ""
  try {
    loading.value = true

    // Standard archive flows (local/server): .zip/.mbz/.tgz/.gz
    let res
    if (backupType.value === "local") {
      if (!localFile.value) throw new Error(t("Please select a backup file (.zip, .mbz, .tgz, .gz)"))
      res = await svc.uploadFile(node.value, localFile.value)
    } else {
      if (!serverFilename.value) throw new Error(t("Please choose a backup from the server"))
      res = await svc.chooseServerFile(node.value, serverFilename.value)
    }
    backupId.value = res.backupId

    if (importOption.value === "select_items") {
      const data = await svc.fetchResources(node.value, backupId.value)
      const groups = Array.isArray(data.tree) ? data.tree : []
      tree.value = groups
      // accept either .notices or .warnings (backend sends 'warnings')
      notices.value = data.notices || data.warnings || []
      step.value = 3
    } else {
      step.value = 2
    }
  } catch (e) {
    error.value = e?.response?.data?.error || e?.message || t("Error selecting source.")
  } finally {
    loading.value = false
  }
}

async function doRestore() {
  error.value = ""
  notice.value = ""
  try {
    loading.value = true
    const payload = {
      importOption: importOption.value,
      sameFileNameOption: sameFileNameOption.value,
      resources: selections.value,
    }
    const res = await svc.restoreBackup(node.value, backupId.value, payload)
    const failedTools = Array.isArray(res.failedTools) ? res.failedTools : []
    // The page redirects right away: a persistent toast is the only message the user will see.
    if (failedTools.length) {
      showWarningNotification(
        t("The import finished, but some content could not be restored: {0}", [failedToolLabels(failedTools)]),
        {
          persistent: true,
        },
      )
    }
    if (res.scormImportDisabled) {
      showWarningNotification(
        t(
          "SCORM learning paths were not imported. To import them, enable SCORM import within course import in the learning path settings.",
        ),
        { persistent: true },
      )
    }
    if (res.gradebookKept) {
      showWarningNotification(
        t("The assessments were not copied because the destination already has marks or certificates of its learners."),
        { persistent: true },
      )
    }
    if (!failedTools.length && !res.scormImportDisabled) {
      notice.value = res.message || t("Import finished")
    }
    step.value = 4
    if (res.redirectUrl) pushWithQuery(res.redirectUrl)
  } catch (e) {
    error.value = e?.response?.data?.error || t("Import failed.")
  } finally {
    loading.value = false
  }
}
</script>
