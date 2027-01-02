<script setup>
import { onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseFileUpload from "../../components/basecomponents/BaseFileUpload.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import baseService from "../../services/baseService"

const { t } = useI18n()
const endpoint = "/admin/certificates-export-data"
const config = { skipCourseContext: true }

const courses = ref([])
const courseId = ref(null)
const file = ref(null)
const loading = ref(true)
const downloading = ref(false)
const error = ref("")

onMounted(async () => {
  try {
    courses.value = (await baseService.get(endpoint, {}, config)).courses
    courseId.value = courses.value[0]?.value ?? null
  } catch {
    error.value = t("An error occurred. Please try again.")
  } finally {
    loading.value = false
  }
})

async function readError(exception) {
  // The answer is a blob here, even for an error.
  try {
    return JSON.parse(await exception.response.data.text()).error
  } catch {
    return ""
  }
}

async function download() {
  error.value = ""
  if (!file.value) {
    error.value = t("Please select a file")
    return
  }

  const data = new FormData()
  data.append("course", courseId.value)
  data.append("file", file.value)
  downloading.value = true
  try {
    const response = await baseService.postRaw(endpoint, data, { ...config, responseType: "blob", timeout: 0 })
    const url = URL.createObjectURL(response.data)
    const link = document.createElement("a")
    link.href = url
    link.download = "certificates.pdf"
    document.body.appendChild(link)
    link.click()
    link.remove()
    setTimeout(() => URL.revokeObjectURL(url), 1000)
  } catch (exception) {
    error.value = (await readError(exception)) || t("An error occurred. Please try again.")
  } finally {
    downloading.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="t('Export certificates')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        :route="{ name: 'AdminReportsCatalog' }"
        icon="back"
        only-icon
        size="small"
        type="tertiary-alternative-text"
      />
    </SectionHeader>
    <Message
      v-if="error"
      severity="error"
      :closable="false"
      >{{ error }}</Message
    >
    <Message
      v-if="downloading"
      severity="info"
      :closable="false"
      >{{ t("Generating file, do not close this tab") }}</Message
    >
    <form
      class="flex w-full max-w-4xl flex-col gap-4"
      @submit.prevent="download"
    >
      <BaseSelect
        id="course"
        v-model="courseId"
        name="course"
        :label="t('Course')"
        :options="courses"
        :disabled="loading || downloading"
        :is-loading="loading"
        filter
      />
      <BaseFileUpload
        id="file"
        name="file"
        accept=".csv"
        :disabled="downloading"
        :label="t('File')"
        @file-selected="file = $event"
      />
      <div>
        <BaseButton
          :label="t('Submit')"
          icon="download"
          type="primary"
          is-submit
          :disabled="loading || !courseId"
          :is-loading="downloading"
        />
      </div>
    </form>
    <section class="flex flex-col gap-2">
      <p>{{ t("The CSV file must look like this") }}</p>
      <pre class="overflow-auto rounded-md border-s-4 border-gray-50 bg-gray-15 p-4 font-mono text-sm">
official_code
code1
code2</pre>
    </section>
  </div>
</template>
