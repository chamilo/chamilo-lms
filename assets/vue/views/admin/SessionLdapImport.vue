<script setup>
import { computed, onMounted, ref, watch } from "vue"
import { onBeforeRouteLeave, useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import Column from "primevue/column"
import Message from "primevue/message"
import BaseAutocomplete from "../../components/basecomponents/BaseAutocomplete.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const { t } = useI18n()
const router = useRouter()
const route = useRoute()
const { requireConfirmation } = useConfirmation()
const endpoint = "/admin/session-ldap-import-data"
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const ou = ref(typeof route.query.ou === "string" ? route.query.ou : String(new Date().getFullYear()))
const session = ref(null)
const options = ref(null)
const items = ref([])
const selected = ref([])
const previewed = ref(false)
const loading = ref(false)
const saving = ref(false)
const result = ref(null)
const error = ref("")
const locked = computed(() => loading.value || saving.value)
const enabled = computed(() => options.value?.enabled && options.value?.available)
const ready = computed(() => enabled.value && Boolean(ou.value?.trim() && session.value?.id) && !locked.value)
const canImport = computed(
  () => ready.value && previewed.value && !result.value && selected.value.length > 0 && selected.value.length <= 200,
)

function report(exception) {
  error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
}
function reset() {
  items.value = []
  selected.value = []
  previewed.value = false
  result.value = null
  error.value = ""
}
watch([ou, session], reset)
async function findSessions(q) {
  try {
    const data = await baseService.get(`${endpoint}/sessions`, { ...context, q }, config)
    return data.items
  } catch (exception) {
    report(exception)
    return []
  }
}
function payload() {
  return { ou: ou.value.trim(), sessionId: session.value.id }
}
async function preview() {
  if (!ready.value) return
  reset()
  loading.value = true
  try {
    const data = await baseService.post(`${endpoint}/preview`, payload(), {}, { ...config, params: context })
    items.value = data.items
    previewed.value = true
  } catch (exception) {
    report(exception)
  } finally {
    loading.value = false
  }
}
function confirmImport() {
  if (!canImport.value) return
  const data = { ...payload(), usernames: selected.value.map(({ username }) => username), confirmed: true }
  requireConfirmation({
    message: t("Import the selected LDAP learners into this session?"),
    accept: () => {
      if (
        canImport.value &&
        data.ou === ou.value.trim() &&
        data.sessionId === session.value.id &&
        JSON.stringify(data.usernames) === JSON.stringify(selected.value.map(({ username }) => username))
      ) {
        execute(data)
      }
    },
  })
}
async function execute(data) {
  saving.value = true
  error.value = ""
  try {
    result.value = await baseService.post(`${endpoint}/execute`, data, {}, { ...config, params: context })
    selected.value = []
  } catch (exception) {
    previewed.value = false
    report(exception)
  } finally {
    saving.value = false
  }
}
function navigate() {
  if (result.value && session.value?.id) {
    router.push({ name: "AdminSessionOverview", query: { id_session: String(session.value.id) } })
  } else {
    router.push({ name: "AdminSessionsSection" })
  }
}
onBeforeRouteLeave(() => !saving.value)
onMounted(async () => {
  loading.value = true
  try {
    options.value = await baseService.get(endpoint, context, config)
  } catch (exception) {
    report(exception)
  } finally {
    loading.value = false
  }
})
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="t('Import LDAP users into a session')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        type="tertiary-alternative-text"
        only-icon
        :disabled="saving"
        @click="navigate"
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
      v-if="options && !enabled"
      severity="warn"
      :closable="false"
      >{{ t("LDAP is not available on this portal.") }}</Message
    >
    <template v-if="enabled">
      <Message
        severity="info"
        :closable="false"
        >{{ t("Select a filter to find a matching string at the end of the OU attribute") }}</Message
      >
      <div class="rounded-lg border border-gray-200 p-4 flex flex-col gap-4">
        <BaseInputText
          id="ldap-ou"
          v-model="ou"
          name="ou"
          :label="t('The OU attribute filter')"
          :disabled="locked"
          maxlength="100"
        />
        <BaseAutocomplete
          id="ldap-session"
          v-model="session"
          :label="t('Session')"
          :search="findSessions"
          option-label="label"
          :disabled="locked"
        />
        <div class="flex justify-end">
          <BaseButton
            :label="t('Search')"
            icon="search"
            type="primary"
            :disabled="!ready"
            @click="preview"
          />
        </div>
      </div>
      <template v-if="previewed && !result">
        <h2 class="text-lg font-semibold">{{ t("Select learners") }}</h2>
        <p>{{ t("Select up to 200 LDAP learners per import.") }}</p>
        <BaseTable
          v-model:selected-items="selected"
          :values="items"
          data-key="username"
          :text-for-empty="t('No data available')"
          :is-loading="loading"
        >
          <Column
            selection-mode="multiple"
            header-style="width: 3rem"
          />
          <Column
            :header="t('Login')"
            field="username"
            sortable
          />
          <Column
            :header="t('First name')"
            field="firstname"
            sortable
          />
          <Column
            :header="t('Name')"
            field="lastname"
            sortable
          />
          <Column
            :header="t('E-mail')"
            field="email"
            sortable
          />
        </BaseTable>
        <p>{{ selected.length }} / {{ items.length }}</p>
        <div class="flex justify-end gap-2">
          <BaseButton
            :label="t('Back to start new search')"
            icon="back"
            type="secondary"
            :disabled="locked"
            @click="reset"
          />
          <BaseButton
            :label="t('Import')"
            icon="import"
            type="success"
            :disabled="!canImport"
            @click="confirmImport"
          />
        </div>
      </template>
      <Message
        v-if="result"
        severity="success"
        :closable="false"
      >
        {{ t("LDAP accounts created") }}: {{ result.created }} · {{ t("Learners enrolled") }}: {{ result.enrolled }} ·
        {{ t("Already enrolled") }}: {{ result.already }}
      </Message>
      <div
        v-if="result"
        class="flex justify-end"
      >
        <BaseButton
          :label="t('Session overview')"
          icon="list"
          type="primary"
          @click="navigate"
        />
      </div>
    </template>
  </div>
</template>
