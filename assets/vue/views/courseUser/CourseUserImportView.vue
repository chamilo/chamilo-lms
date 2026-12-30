<template>
  <section class="space-y-6">
    <SectionHeader :title="userType === TEACHER ? t('Import teachers') : t('Import learners')">
      <BaseButton
        :label="t('Back')"
        :route="buildListRoute()"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
      />
    </SectionHeader>

    <div>
      <div class="space-y-5">
        <BaseFileUpload
          accept=".csv,.txt,text/csv"
          :label="t('Select CSV file')"
          name="import_file"
          @file-selected="selectedFile = $event"
        />

        <BaseCheckbox
          id="course-user-import-replace"
          v-model="replaceUsers"
          :label="t('Unsubscribe users already added')"
          name="replace"
        />

        <div class="flex flex-wrap gap-2">
          <BaseButton
            :disabled="!selectedFile || !canImport"
            :is-loading="saving"
            :label="t('Import')"
            icon="import"
            type="success"
            @click="runImport"
          />
          <BaseButton
            :label="t('Cancel')"
            :route="buildListRoute()"
            icon="close"
            type="tertiary-alternative"
          />
        </div>
      </div>
    </div>

    <BaseMessage
      :title="t('The CSV file must look like this')"
      type="info"
    >
      <div class="grid gap-4 md:grid-cols-2">
        <pre class="overflow-auto rounded-lg bg-white p-4">{{ sampleByUsername }}</pre>
        <pre class="overflow-auto rounded-lg bg-white p-4">{{ sampleById }}</pre>
      </div>
    </BaseMessage>

    <BaseMessage
      v-if="invalidRows.length > 0"
      type="danger"
    >
      <p class="font-semibold">{{ t("Errors when importing file") }}</p>
      <pre class="mt-3 max-h-64 overflow-auto text-caption">{{ JSON.stringify(invalidRows, null, 2) }}</pre>
    </BaseMessage>

    <BaseMessage
      v-if="failedRows.length > 0"
      type="warning"
    >
      <p class="font-semibold">{{ t("Some users could not be subscribed") }}</p>
      <ul class="mt-2 list-disc ps-5 text-body-2">
        <li
          v-for="row in failedRows"
          :key="row.id"
        >
          #{{ row.id }} — {{ row.message }}
        </li>
      </ul>
    </BaseMessage>
  </section>
</template>

<script setup>
import { computed, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseFileUpload from "../../components/basecomponents/BaseFileUpload.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import courseUserService from "../../services/courseUserService"
import { useRouteCourseContext } from "../../composables/useRouteCourseContext"
import { useNotification } from "../../composables/notification"

const TEACHER = 1

const { t } = useI18n()
const { showErrorNotification, showSuccessNotification } = useNotification()
const route = useRoute()
const { cid, sid, gid, contextQuery } = useRouteCourseContext()

const selectedFile = ref(null)
const replaceUsers = ref(false)
const saving = ref(false)
const canImport = ref(false)
const sampleByUsername = ref("username\njdoe")
const sampleById = ref("id\n23")
const invalidRows = ref([])
const failedRows = ref([])

const userType = computed(() => (Number(route.query.type) === TEACHER ? TEACHER : 5))

function requestParams() {
  return {
    cid: cid.value,
    sid: sid.value,
    gid: gid.value,
    type: userType.value,
  }
}

function buildListRoute() {
  return { name: "CourseUserList", params: route.params, query: { ...contextQuery.value, type: userType.value } }
}

async function loadImportConfiguration() {
  try {
    const response = await courseUserService.getImport(requestParams())
    canImport.value = Boolean(response.canImport)
    sampleByUsername.value = response.sampleByUsername || sampleByUsername.value
    sampleById.value = response.sampleById || sampleById.value
  } catch (error) {
    console.error("[CourseUser] Failed to load import configuration", error)
    showErrorNotification(error?.response?.data?.detail || error?.message || t("An error occurred"))
  }
}

async function runImport() {
  if (!selectedFile.value) {
    return
  }

  saving.value = true
  invalidRows.value = []
  failedRows.value = []

  try {
    const response = await courseUserService.importCsv(selectedFile.value, replaceUsers.value, requestParams())
    invalidRows.value = response.invalidRows || []
    failedRows.value = response.failed || []

    if (response.success) {
      showSuccessNotification(response.message || t("List of users subscribed to course"))
      return
    }

    showErrorNotification(response.message || t("Errors when importing file"))
  } catch (error) {
    console.error("[CourseUser] Failed to import course users", error)
    showErrorNotification(error?.response?.data?.detail || error?.message || t("An error occurred"))
  } finally {
    saving.value = false
  }
}

onMounted(loadImportConfiguration)
</script>
