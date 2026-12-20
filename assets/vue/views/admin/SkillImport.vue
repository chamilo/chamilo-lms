<script setup>
import { computed, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import Column from "primevue/column"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseFileUpload from "../../components/basecomponents/BaseFileUpload.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const endpoint = "/admin/skill-import-data"
const config = { skipCourseContext: true, timeout: 0 }
const fileInput = ref(null)
const file = ref(null)
const allowed = ref(false)
const busy = ref(true)
const error = ref("")
const preview = ref(null)
const result = ref(null)
const topLevel = computed(() => preview.value?.items.filter((item) => item.parentId === null).length ?? 0)

function report(exception, fallback) {
  const data = exception?.response?.data
  const message = typeof data?.error === "string" ? data.error : fallback
  error.value =
    Number.isInteger(data?.record) && data.record > 0 ? `${t("Line")} ${data.record}: ${t(message)}` : t(message)
}

onMounted(async () => {
  try {
    const data = await baseService.get(endpoint, {}, config)
    allowed.value = data.allowed === true
    if (!allowed.value) error.value = t("Access denied")
  } catch (exception) {
    report(exception, "Access denied")
  } finally {
    busy.value = false
  }
})

/**
 * Keep the picked CSV file and clear the previous preview.
 * @param {File} selected - The picked file.
 */
function selectFile(selected) {
  file.value = selected ?? null
  preview.value = null
  result.value = null
  error.value = ""
}

async function validateFile() {
  if (!allowed.value || busy.value || !file.value) return
  busy.value = true
  error.value = ""
  preview.value = null
  result.value = null
  try {
    const payload = new FormData()
    payload.append("import_file", file.value)
    const response = await baseService.post(`${endpoint}/preview`, payload, {}, config)
    if (!Array.isArray(response.items) || !response.items.length || typeof response.fingerprint !== "string") {
      throw new Error("Invalid skill import preview")
    }
    preview.value = response
  } catch (exception) {
    report(exception, "An error occurred. Please try again.")
  } finally {
    busy.value = false
  }
}

function confirmImport() {
  if (!allowed.value || busy.value || !file.value || !preview.value) return
  const selected = file.value
  const fingerprint = preview.value.fingerprint
  requireConfirmation({
    message: t("Import these skills? Importing the same file again creates new skills."),
    accept: async () => {
      if (busy.value || file.value !== selected || preview.value?.fingerprint !== fingerprint) return
      busy.value = true
      error.value = ""
      // Require another preview before retrying, including after an uncertain network response.
      preview.value = null
      try {
        const payload = new FormData()
        payload.append("import_file", selected)
        payload.append("fingerprint", fingerprint)
        const response = await baseService.post(`${endpoint}/commit`, payload, {}, config)
        if (
          !Number.isInteger(response.created) ||
          !Array.isArray(response.items) ||
          response.created !== response.items.length
        ) {
          throw new Error("Invalid skill import response")
        }
        result.value = response
        file.value = null
        fileInput.value?.clear()
      } catch (exception) {
        report(exception, "Skill import failed. Check the skill list before retrying.")
      } finally {
        busy.value = false
      }
    },
  })
}
</script>

<template>
  <div
    class="flex flex-col gap-6"
    data-testid="skill-import-page"
  >
    <SectionHeader :title="t('Import skills from a CSV file')">
      <BaseButton
        v-if="!busy"
        :label="t('Back')"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
        :route="{ name: 'AdminSkillDefinitions' }"
      />
    </SectionHeader>
    <p
      v-if="error"
      role="alert"
      class="text-danger"
      data-testid="skill-import-error"
    >
      {{ error }}
    </p>
    <p
      v-if="busy"
      role="status"
    >
      {{ t("In progress") }}
    </p>
    <template v-if="allowed">
      <form
        class="flex flex-col gap-4"
        @submit.prevent="validateFile"
      >
        <BaseFileUpload
          class="mb-0"
          id="skill-import-file"
          ref="fileInput"
          name="import_file"
          accept=".csv,text/csv"
          :disabled="busy"
          :label="t('CSV file import location')"
          required
          @file-selected="selectFile"
          @file-removed="selectFile(null)"
        />
        <a
          href="/main/skills/skill_example.csv"
          download
          class="text-primary w-fit"
          >{{ t("Example CSV file") }}</a
        >
        <p>{{ t("Skill imports require comma-separated UTF-8 CSV files. Maximum: 5 MiB and 5000 skills.") }}</p>
        <div class="flex flex-wrap justify-end gap-2">
          <BaseButton
            :label="t('Validate file')"
            icon="check"
            type="primary"
            is-submit
            data-testid="skill-import-preview-button"
            :disabled="busy || !file"
            :is-loading="busy"
          />
        </div>
      </form>
      <section
        v-if="preview"
        class="flex flex-col gap-3"
        data-testid="skill-import-preview"
      >
        <SectionHeader
          :title="t('Import preview')"
          size="3"
          :show-student-view-button="false"
        />
        <p>{{ t("Skills") }}: {{ preview.items.length }} — {{ t("Top-level skills") }}: {{ topLevel }}</p>
        <p>{{ t("No skills have been imported yet.") }}</p>
        <BaseTable
          :values="preview.items"
          :total-items="preview.items.length"
          data-key="id"
        >
          <Column
            :header="t('Line')"
            field="record"
          />
          <Column
            :header="t('CSV ID')"
            field="id"
            sortable
          />
          <Column
            :header="t('Title')"
            field="title"
            sortable
          />
          <Column :header="t('Parent')">
            <template #body="{ data }">{{
              data.parentId === null ? t("Top level") : `${data.parentTitle} (#${data.parentId})`
            }}</template>
          </Column>
        </BaseTable>
        <div class="flex justify-end">
          <BaseButton
            :label="t('Import')"
            icon="import"
            type="success"
            data-testid="skill-import-commit-button"
            :disabled="busy"
            @click="confirmImport"
          />
        </div>
      </section>
      <section
        v-if="result"
        class="flex flex-col gap-3"
        data-testid="skill-import-result"
      >
        <p
          class="text-success"
          role="status"
        >
          {{ t("File imported") }} — {{ t("Created") }}: {{ result.created }}
        </p>
        <BaseTable
          :values="result.items"
          :total-items="result.items.length"
          data-key="skillId"
        >
          <Column
            :header="t('CSV ID')"
            field="sourceId"
          />
          <Column
            :header="t('Title')"
            field="title"
          />
          <Column
            :header="t('ID')"
            field="skillId"
          />
        </BaseTable>
      </section>
      <section class="flex flex-col gap-2">
        <p>{{ t("The CSV file must look like this") }}</p>
        <pre class="w-full overflow-auto bg-gray-15 border-s-4 border-gray-50 p-4 rounded-md text-sm font-mono">
id,parent_id,title,description
2,1,Programming,Programming skills
3,2,PHP,PHP development</pre>
        <p>{{ t("CSV identifiers refer only to this file. Empty, 0 or implicit parent 1 means top level.") }}</p>
        <p>{{ t("Only id, parent_id, title (or name) and optional description are supported.") }}</p>
        <p>{{ t("Importing the same file again creates new skills. Existing skills are not updated.") }}</p>
      </section>
    </template>
  </div>
</template>
