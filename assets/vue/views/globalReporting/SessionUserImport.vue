<script setup>
import { computed, ref, watch } from "vue"
import { useRoute } from "vue-router"
import { useI18n } from "vue-i18n"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseFileUpload from "../../components/basecomponents/BaseFileUpload.vue"
import BaseRadioButtons from "../../components/basecomponents/BaseRadioButtons.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import baseService from "../../services/baseService"

const { t } = useI18n()
const route = useRoute()

const sessionId = computed(() => Number(route.params.sessionId))
const endpoint = computed(() => `/api/global-reporting/sessions/${sessionId.value}/user-import`)
const sessionTitle = ref("")
const file = ref(null)
const fileInputKey = ref(0)
const format = ref("xml")
const sendMail = ref("0")
const isLoading = ref(false)
const error = ref("")
const errors = ref([])
const users = ref([])

const formats = [
  { label: "XML", value: "xml" },
  { label: "CSV", value: "csv" },
]
const mailOptions = computed(() => [
  { label: t("Yes"), value: "1" },
  { label: t("No"), value: "0" },
])
const fields = ["LastName", "FirstName", "Email", "UserName", "Password", "OfficialCode", "PhoneNumber"]
const mandatory = ["LastName", "FirstName", "Email"]
const examples = [
  ["Montoya", "Julio", "julio@example.com", "jmontoya", "123456789", "code1", "3141516"],
  ["Doewing", "Johny", "johny@example.com", "jdoewing", "123456789", "code2", "3141516"],
]

function showError(exception) {
  const data = exception?.response?.data || {}
  errors.value = Array.isArray(data.errors) ? data.errors : []
  if (errors.value.length) return
  error.value =
    403 === exception?.response?.status
      ? t(
          "You are not allowed to see this page. Either your connection has expired or you are trying to access a page for which you do not have the sufficient privileges.",
        )
      : data.error || t("An error occurred. Please try again.")
}

async function load() {
  sessionTitle.value = ""
  error.value = ""
  errors.value = []
  users.value = []
  try {
    sessionTitle.value = (await baseService.get(endpoint.value, {}, { skipCourseContext: true })).title
  } catch (exception) {
    showError(exception)
  }
}

function selectFile(selected) {
  file.value = selected
  // The format follows the file, as the server needs both to match.
  const extension = selected?.name.split(".").pop().toLowerCase()
  if (formats.some(({ value }) => value === extension)) {
    format.value = extension
  }
}

async function submit() {
  error.value = ""
  errors.value = []
  users.value = []
  if (!file.value) {
    error.value = t("Please select a file")
    return
  }

  const data = new FormData()
  data.append("import_file", file.value)
  data.append("file_type", format.value)
  data.append("sendMail", sendMail.value)
  isLoading.value = true
  try {
    users.value = (await baseService.post(endpoint.value, data, {}, { skipCourseContext: true })).users
    file.value = null
    fileInputKey.value++
  } catch (exception) {
    showError(exception)
  } finally {
    isLoading.value = false
  }
}

watch(sessionId, load, { immediate: true })
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="t('Import users list')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        only-icon
        size="small"
        type="tertiary-alternative-text"
        :route="{ name: 'GlobalReportingCourses', query: { sessionId: String(sessionId) } }"
      />
    </SectionHeader>

    <Message
      v-if="error"
      severity="error"
      :closable="false"
      >{{ error }}</Message
    >
    <Message
      v-if="errors.length"
      severity="error"
      :closable="false"
    >
      <ul class="list-disc ps-5">
        <li
          v-for="(item, index) in errors"
          :key="index"
        >
          <strong>{{ item.message }}</strong
          ><template v-if="item.name">: {{ item.name }}</template>
        </li>
      </ul>
    </Message>
    <Message
      v-if="users.length"
      :severity="users.every((user) => user.added) ? 'success' : 'warn'"
      :closable="false"
      data-testid="session-user-import-results"
    >
      <p class="font-semibold">{{ t("File imported") }}</p>
      <ul class="list-disc ps-5">
        <li
          v-for="(user, index) in users"
          :key="index"
        >
          <strong>{{ user.name }} ({{ user.username }})</strong> - {{ user.messages.join(" - ") }}
        </li>
      </ul>
    </Message>

    <template v-if="sessionTitle">
      <p>
        {{ t("Session") }}: <strong>{{ sessionTitle }}</strong>
      </p>
      <form
        class="flex flex-col gap-4"
        @submit.prevent="submit"
      >
        <BaseFileUpload
          id="import_file"
          :key="fileInputKey"
          name="import_file"
          accept=".xml,.csv"
          :disabled="isLoading"
          :label="t('Import file')"
          required
          @file-selected="selectFile"
        />
        <BaseRadioButtons
          v-model="format"
          name="file_type"
          :title="t('File type')"
          :options="formats"
        />
        <div class="flex flex-wrap gap-4">
          <a
            href="/main/admin/example.xml"
            download
            class="underline"
            >{{ t("Example XML file") }}</a
          >
          <a
            href="/main/admin/example.csv"
            download
            class="underline"
            >{{ t("Example CSV file") }}</a
          >
        </div>
        <BaseRadioButtons
          v-model="sendMail"
          name="sendMail"
          :title="t('Send a mail to users')"
          :options="mailOptions"
        />
        <div>
          <BaseButton
            :label="t('Validate')"
            icon="save"
            type="success"
            is-submit
            :is-loading="isLoading"
          />
        </div>
      </form>

      <section class="flex flex-col gap-2">
        <p>{{ t("The CSV file must look like this") }} ({{ t("Fields in bold are mandatory.") }})</p>
        <pre
          class="w-full overflow-auto rounded-md border-s-4 border-gray-50 bg-gray-15 p-4 font-mono text-sm"
        ><template v-for="(field, index) in fields" :key="field"><strong v-if="mandatory.includes(field)">{{ field }}</strong><template v-else>{{ field }}</template>{{ index + 1 < fields.length ? "," : "\n" }}</template>{{ examples.map((row) => row.join(",")).join("\n") }}</pre>
        <p>{{ t("The XML file must look like this") }} ({{ t("Fields in bold are mandatory.") }})</p>
        <pre
          class="w-full overflow-auto rounded-md border-s-4 border-gray-50 bg-gray-15 p-4 font-mono text-sm"
        >&lt;?xml version="1.0" encoding="UTF-8"?&gt;
&lt;Contacts&gt;
    &lt;Contact&gt;
<template v-for="(field, index) in fields" :key="field">        <strong v-if="mandatory.includes(field)">&lt;{{ field }}&gt;{{ examples[0][index] }}&lt;/{{ field }}&gt;</strong><template v-else>&lt;{{ field }}&gt;{{ examples[0][index] }}&lt;/{{ field }}&gt;</template>{{ "\n" }}</template>    &lt;/Contact&gt;
&lt;/Contacts&gt;</pre>
      </section>
    </template>
  </div>
</template>
