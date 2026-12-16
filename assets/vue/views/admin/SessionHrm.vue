<script setup>
import { computed, ref, watch } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { requireConfirmation } = useConfirmation()
const positiveId = (value) =>
  typeof value === "string" && /^\d+$/.test(value) && Number.isSafeInteger(Number(value)) ? Number(value) : 0
const userId = computed(() => positiveId(route.params.userId))
const origin = computed(() => positiveId(route.query.id_session))
const back = computed(() =>
  origin.value
    ? { name: "AdminSessionOverview", query: { id_session: String(origin.value) } }
    : { name: "AdminUserList" },
)
const endpoint = computed(() => `/admin/session-hrm-data/${userId.value}`)
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const data = ref(null)
const selected = ref(new Map())
const query = ref("")
const appliedQuery = ref("")
const page = ref(1)
const loading = ref(false)
const saving = ref(false)
const uncertain = ref(false)
const error = ref("")
let sequence = 0
const initialIds = computed(() => new Set((data.value?.assigned || []).map((item) => item.id)))
const added = computed(() => [...selected.value.keys()].filter((id) => !initialIds.value.has(id)))
const removed = computed(() => [...initialIds.value].filter((id) => !selected.value.has(id)))
const dirty = computed(() => added.value.length + removed.value.length > 0)
const canEdit = computed(() => data.value && !loading.value && !saving.value && !uncertain.value)
const assigned = computed(() => [...selected.value.values()].sort((a, b) => a.label.localeCompare(b.label)))
const available = computed(() => {
  const items = [
    ...(data.value?.items || []),
    ...(data.value?.assigned || []).filter((item) => !item.protected && !selected.value.has(item.id)),
  ]
  return [...new Map(items.map((item) => [item.id, item])).values()].filter((item) => !selected.value.has(item.id))
})

async function load(targetPage = 1, reset = false) {
  const current = ++sequence
  if (reset) {
    data.value = null
    selected.value = new Map()
    uncertain.value = false
  }
  error.value = ""
  if (!userId.value) {
    error.value = t("Invalid selection.")
    return
  }
  loading.value = true
  try {
    const response = await baseService.get(
      endpoint.value,
      { ...context, q: appliedQuery.value, page: targetPage },
      config,
    )
    if (current !== sequence) return
    if (!Array.isArray(response.items) || !Array.isArray(response.assigned))
      throw new Error("Invalid HRM assignment response")
    if (!reset && data.value && data.value.revision !== response.revision) {
      uncertain.value = true
      error.value = t("The selection has changed. Reload before saving.")
      return
    }
    if (!data.value) selected.value = new Map(response.assigned.map((item) => [item.id, item]))
    data.value = response
    page.value = targetPage
  } catch (exception) {
    if (current === sequence)
      error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    if (current === sequence) loading.value = false
  }
}
function search() {
  appliedQuery.value = query.value.trim()
  load(1)
}
function move(item, add) {
  if (!canEdit.value || item.protected) return
  const next = new Map(selected.value)
  if (add) next.set(item.id, item)
  else next.delete(item.id)
  const count =
    [...next.keys()].filter((id) => !initialIds.value.has(id)).length +
    [...initialIds.value].filter((id) => !next.has(id)).length
  if (count > 200) {
    error.value = t("Maximum 200 changes per save.")
    return
  }
  selected.value = next
}
function navigate() {
  if (saving.value) return
  const destination = back.value
  if (dirty.value)
    requireConfirmation({ message: t("Discard unsaved selections?"), accept: () => router.push(destination) })
  else router.push(destination)
}
function refresh() {
  if (dirty.value) requireConfirmation({ message: t("Discard unsaved selections?"), accept: () => load(1, true) })
  else load(1, true)
}
function confirmSave() {
  if (!canEdit.value || !dirty.value) return
  const current = sequence
  requireConfirmation({
    message: t("Please confirm your choice"),
    accept: () => {
      if (sequence === current) save()
    },
  })
}
async function save() {
  if (!canEdit.value || !dirty.value) return
  const current = sequence
  const destination = back.value
  saving.value = true
  error.value = ""
  try {
    await baseService.post(
      endpoint.value,
      { added: added.value, removed: removed.value, revision: data.value.revision },
      {},
      { ...config, params: context },
    )
    if (current === sequence) await router.push(destination)
  } catch (exception) {
    if (current !== sequence) return
    uncertain.value = !exception?.response || exception.response.status >= 500 || exception.response.status === 409
    error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    saving.value = false
  }
}
watch(
  userId,
  () => {
    query.value = ""
    appliedQuery.value = ""
    load(1, true)
  },
  { immediate: true },
)
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="t('Assign sessions')"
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
    <BaseButton
      v-if="uncertain"
      :label="t('Refresh')"
      icon="refresh"
      type="primary-text"
      @click="refresh"
    />
    <p
      v-if="loading"
      role="status"
    >
      {{ t("Loading...") }}
    </p>
    <template v-if="data">
      <div class="rounded-lg border border-gray-20 bg-gray-10 p-4">
        <p class="text-sm text-gray-70">{{ t("User") }}</p>
        <p class="font-semibold">{{ data.userLabel }}</p>
      </div>
      <div class="grid gap-4 lg:grid-cols-2">
        <section class="rounded-lg border border-gray-20">
          <h3 class="border-b border-gray-20 bg-gray-10 p-3 font-semibold">{{ t("Available sessions") }}</h3>
          <form
            class="flex items-center gap-2 p-3"
            @submit.prevent="search"
          >
            <div class="min-w-0 flex-1">
              <BaseInputText
                id="session-hrm-search"
                v-model="query"
                name="q"
                :label="t('Search')"
                maxlength="150"
              />
            </div>
            <BaseButton
              :label="t('Search')"
              icon="search"
              type="primary"
              is-submit
              :disabled="loading || saving || uncertain"
            />
          </form>
          <div class="h-80 overflow-y-auto p-2">
            <p
              v-if="!available.length && !loading"
              class="p-3 text-sm"
            >
              {{ t("No results found") }}
            </p>
            <div
              v-for="item in available"
              :key="item.id"
              class="flex items-center justify-between gap-2 border-b border-gray-20 p-3"
            >
              <span class="min-w-0 break-words">{{ item.label }}</span>
              <BaseButton
                :id="`session-hrm-add-${item.id}`"
                :label="t('Add')"
                icon="chevron-right"
                type="primary-text"
                only-icon
                size="small"
                :disabled="!canEdit"
                @click="move(item, true)"
              />
            </div>
          </div>
          <div class="flex items-center justify-center gap-3 border-t border-gray-20 p-2">
            <BaseButton
              :label="t('Previous')"
              icon="chevron-left"
              type="tertiary-alternative-text"
              only-icon
              size="small"
              :disabled="page <= 1 || !canEdit"
              @click="load(page - 1)"
            />
            <span>{{ t("Page") }} {{ page }}</span>
            <BaseButton
              :label="t('Next')"
              icon="chevron-right"
              type="tertiary-alternative-text"
              only-icon
              size="small"
              :disabled="!data.hasMore || !canEdit"
              @click="load(page + 1)"
            />
          </div>
        </section>
        <section class="rounded-lg border border-gray-20">
          <div class="flex justify-between border-b border-gray-20 bg-gray-10 p-3">
            <h3 class="font-semibold">{{ t("Assigned sessions") }}</h3>
            <span>{{ assigned.length }}</span>
          </div>
          <div class="h-96 overflow-y-auto p-2">
            <p
              v-if="!assigned.length"
              class="p-3 text-sm"
            >
              {{ t("No selection") }}
            </p>
            <div
              v-for="item in assigned"
              :key="item.id"
              class="flex items-center justify-between gap-2 border-b border-gray-20 p-3"
            >
              <span class="min-w-0 break-words">{{ item.label }}</span>
              <span
                v-if="item.protected"
                class="text-sm text-gray-70"
                >{{ t("Read only") }}</span
              >
              <BaseButton
                v-else
                :id="`session-hrm-remove-${item.id}`"
                :label="t('Remove')"
                icon="chevron-left"
                type="primary-text"
                only-icon
                size="small"
                :disabled="!canEdit"
                @click="move(item, false)"
              />
            </div>
          </div>
        </section>
      </div>
      <div class="flex justify-end gap-2">
        <BaseButton
          :label="t('Cancel')"
          type="tertiary-alternative"
          :disabled="saving"
          @click="navigate"
        />
        <BaseButton
          name="session_hrm_save"
          :label="t('Save')"
          icon="save"
          type="success"
          :disabled="!canEdit || !dirty"
          @click="confirmSave"
        />
      </div>
    </template>
  </div>
</template>
