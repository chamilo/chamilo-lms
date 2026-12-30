<script setup>
import { computed, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import AccessUrlDualList from "../../components/accessurl/AccessUrlDualList.vue"
import LayoutFormButtons from "../../components/layout/LayoutFormButtons.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const props = defineProps({ kind: { type: String, required: true } })
const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const route = useRoute()
const router = useRouter()
const promotion = computed(() => props.kind === "promotions")
const id = computed(() => Number(route.params.id))
const endpoint = computed(() => `/admin/career-management-data/${props.kind}/operations/${id.value}`)
const back = computed(() => ({ name: promotion.value ? "AdminPromotionList" : "AdminCareerList" }))
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const state = ref(null)
const selected = ref([])
const status = ref(1)
const careerId = ref(null)
const loading = ref(false)
const saving = ref(false)
const uncertain = ref(false)
const error = ref("")
const saved = ref(false)
let sequence = 0
const statuses = computed(() => [
  { value: 1, label: t(promotion.value ? "Active" : "Unarchived") },
  { value: 0, label: t(promotion.value ? "Inactive" : "Archived") },
])
const original = computed(() => new Set((state.value?.assigned || []).map((item) => item.id)))
const all = computed(() => [...(state.value?.available || []), ...(state.value?.assigned || [])])
const selectedSet = computed(() => new Set(selected.value))
const assigned = computed(() => all.value.filter((item) => selectedSet.value.has(item.id)))
const available = computed(() => all.value.filter((item) => !selectedSet.value.has(item.id)))
const added = computed(() => assigned.value.filter((item) => !original.value.has(item.id)))
const removed = computed(() => [...original.value].filter((item) => !selectedSet.value.has(item)))
const dirty = computed(
  () =>
    !!state.value &&
    (status.value !== state.value.status ||
      careerId.value !== state.value.careerId ||
      added.value.length > 0 ||
      removed.value.length > 0),
)
const blocked = computed(() => loading.value || saving.value || uncertain.value)

async function load() {
  const current = ++sequence
  state.value = null
  selected.value = []
  error.value = ""
  saved.value = false
  uncertain.value = false
  loading.value = true
  try {
    const response = await baseService.get(endpoint.value, context, config)
    if (current !== sequence) return
    state.value = response
    selected.value = response.assigned.map((item) => item.id)
    status.value = response.status
    careerId.value = response.careerId
  } catch (exception) {
    if (current === sequence)
      error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    if (current === sequence) loading.value = false
  }
}
function updateSelection(items, add) {
  if (blocked.value) return
  const next = new Set(selected.value)
  for (const item of items) {
    if (add) next.add(item.id)
    else next.delete(item.id)
  }
  const changes =
    [...next].filter((item) => !original.value.has(item)).length +
    [...original.value].filter((item) => !next.has(item)).length
  if (changes > 200) {
    error.value = t("Maximum 200 changes per save.")
    return
  }
  selected.value = [...next]
  error.value = ""
  saved.value = false
}
function goBack() {
  if (saving.value) return
  const destination = back.value
  if (dirty.value)
    requireConfirmation({ message: t("Discard unsaved selections?"), accept: () => router.push(destination) })
  else router.push(destination)
}
function refresh() {
  if (saving.value || loading.value) return
  if (dirty.value && !uncertain.value) requireConfirmation({ message: t("Discard unsaved selections?"), accept: load })
  else load()
}
function confirmSave() {
  if (!dirty.value || blocked.value) return
  const current = sequence
  requireConfirmation({
    message: t(
      "Changing the status changes the visibility of related sessions. Adding a session may move it from another promotion. Continue?",
    ),
    accept: () => {
      if (current === sequence) save()
    },
  })
}
async function save() {
  if (!dirty.value || blocked.value) return
  const current = sequence
  saving.value = true
  error.value = ""
  try {
    await baseService.post(
      endpoint.value,
      {
        status: status.value,
        careerId: careerId.value,
        added: added.value.map(({ id, promotionId }) => ({ id, promotionId })),
        removed: removed.value,
        revision: state.value.revision,
      },
      {},
      { ...config, params: context },
    )
    if (current === sequence) {
      await load()
      saved.value = !!state.value
    }
  } catch (exception) {
    if (current !== sequence) return
    uncertain.value = !exception?.response || exception.response.status === 409 || exception.response.status >= 500
    error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    saving.value = false
  }
}
watch(endpoint, load, { immediate: true })
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="t(promotion ? 'Subscribe sessions to promotions' : 'Settings')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        type="tertiary-alternative-text"
        only-icon
        size="small"
        :disabled="saving"
        @click="goBack"
      />
      <BaseButton
        :label="t('Refresh')"
        icon="refresh"
        type="primary-text"
        only-icon
        size="small"
        :disabled="saving || loading"
        @click="refresh"
      />
    </SectionHeader>
    <Message
      v-if="error"
      severity="error"
      :closable="false"
      >{{ error }}</Message
    >
    <Message
      v-if="saved"
      severity="success"
      :closable="false"
      >{{ t("Changes saved") }}</Message
    >
    <p
      v-if="loading"
      role="status"
    >
      {{ t("Loading...") }}
    </p>
    <form
      v-if="state"
      class="flex w-full max-w-5xl flex-col gap-4"
      @submit.prevent="confirmSave"
    >
      <h2 class="break-words">{{ state.title }}</h2>
      <div class="grid max-w-4xl gap-4 sm:grid-cols-2">
        <BaseSelect
          id="operation-status"
          v-model="status"
          name="status"
          :label="t('Status')"
          :options="statuses"
          :disabled="blocked || state.protectedCount > 0"
        />
        <BaseSelect
          v-if="promotion"
          id="operation-career"
          v-model="careerId"
          name="career_id"
          :label="t('Career')"
          :options="state.careers"
          filter
          :disabled="blocked || state.protectedCount > 0"
        />
      </div>
      <p>
        {{ t("Sessions") }}: {{ state.sessionCount }}
        <span v-if="!promotion"> — {{ t("Promotions") }}: {{ state.promotionCount }}</span>
      </p>
      <Message
        v-if="state.protectedCount > 0"
        severity="warn"
        :closable="false"
        >{{ t("Some related sessions are shared with or belong to another portal.") }} ({{
          state.protectedCount
        }})</Message
      >
      <Message
        severity="info"
        :closable="false"
        >{{ t("Changing the status changes the visibility of related sessions.") }}</Message
      >
      <AccessUrlDualList
        v-if="promotion"
        :available="available"
        :assigned="assigned"
        :available-title="t('Sessions not subscribed')"
        :assigned-title="t('Sessions in this promotion')"
        :disabled="blocked"
        @add="updateSelection([$event], true)"
        @remove="updateSelection([$event], false)"
        @add-all="updateSelection($event, true)"
        @remove-all="updateSelection(assigned, false)"
      />
      <LayoutFormButtons>
        <BaseButton
          :label="t('Cancel')"
          icon="close"
          type="tertiary-alternative"
          :disabled="saving"
          @click="goBack"
        />
        <BaseButton
          :label="t('Save')"
          icon="save"
          type="success"
          is-submit
          :disabled="blocked || !dirty"
          :is-loading="saving"
        />
      </LayoutFormButtons>
    </form>
  </div>
</template>
