<script setup>
import { computed, ref, watch } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import LayoutFormButtons from "../../components/layout/LayoutFormButtons.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const route = useRoute()
const router = useRouter()
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const id = computed(() =>
  typeof route.query.id_category === "string" &&
  /^\d+$/.test(route.query.id_category) &&
  Number.isSafeInteger(Number(route.query.id_category))
    ? Number(route.query.id_category)
    : 0,
)
const endpoint = computed(() => `/admin/session-category-data/assignment/${id.value}`)
const state = ref(null)
const categorySelectKey = ref(0)
const categoryOptions = computed(() => [
  { value: "0", label: t("Select category") },
  ...(state.value?.categories || []).map(({ id, title }) => ({ value: String(id), label: title })),
])
const selected = ref([])
const filters = ref(["", ""])
const marks = ref([[], []])
const loading = ref(false)
const saving = ref(false)
const uncertain = ref(false)
const error = ref("")
const success = ref(false)
let sequence = 0
const back = computed(() => ({
  name: state.value?.canList === false ? "AdminSessionList" : "AdminSessionCategoryList",
}))
const initial = computed(() => new Set((state.value?.assigned || []).map((row) => row.id)))
const all = computed(() =>
  [...(state.value?.available || []), ...(state.value?.assigned || [])].sort(
    (a, b) => a.title.localeCompare(b.title) || a.id - b.id,
  ),
)
const selectedSet = computed(() => new Set(selected.value))
const added = computed(() => all.value.filter((row) => selectedSet.value.has(row.id) && !initial.value.has(row.id)))
const removed = computed(() => [...initial.value].filter((item) => !selectedSet.value.has(item)))
const dirty = computed(() => added.value.length + removed.value.length > 0)
const canEdit = computed(() => !!state.value?.category && !loading.value && !saving.value && !uncertain.value)
const panels = computed(() =>
  [false, true].map((assigned, index) => ({
    label: assigned ? "List of sessions in the categories" : "List of sessions on the platform",
    items: all.value.filter(
      (row) =>
        selectedSet.value.has(row.id) === assigned &&
        row.title.toLowerCase().includes(filters.value[index].trim().toLowerCase()),
    ),
  })),
)

async function load() {
  const current = ++sequence
  state.value = null
  selected.value = []
  filters.value = ["", ""]
  marks.value = [[], []]
  error.value = ""
  uncertain.value = false
  success.value = false
  loading.value = true
  try {
    const response = await baseService.get(endpoint.value, context, config)
    if (current !== sequence) return
    state.value = response
    selected.value = (response.assigned || []).map((row) => row.id)
  } catch (exception) {
    if (current === sequence)
      error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    if (current === sequence) loading.value = false
  }
}
function move(index) {
  if (!canEdit.value) return
  const next = new Set(selected.value)
  const visible = new Set(panels.value[index].items.map((row) => row.id))
  for (const item of marks.value[index]) {
    if (!visible.has(item)) continue
    if (index === 0) next.add(item)
    else next.delete(item)
  }
  const changes =
    [...next].filter((item) => !initial.value.has(item)).length +
    [...initial.value].filter((item) => !next.has(item)).length
  if (changes > 200) {
    error.value = t("Maximum 200 changes per save.")
    return
  }
  selected.value = [...next]
  marks.value = [[], []]
  error.value = ""
  success.value = false
}
function changeCategory(event) {
  const target = event.value
  // Keep the current category visible until navigation is accepted.
  categorySelectKey.value++
  if (saving.value || loading.value || target === String(id.value)) return
  const destination = { name: "AdminSessionCategoryAssign", query: target === "0" ? {} : { id_category: target } }
  if (dirty.value)
    requireConfirmation({ message: t("Discard unsaved selections?"), accept: () => router.push(destination) })
  else router.push(destination)
}
function navigate() {
  if (saving.value) return
  const destination = back.value
  if (dirty.value)
    requireConfirmation({ message: t("Discard unsaved selections?"), accept: () => router.push(destination) })
  else router.push(destination)
}
function confirmSave() {
  if (!canEdit.value || !dirty.value || selected.value.length + state.value.protectedCount === 0) return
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
  saving.value = true
  error.value = ""
  try {
    await baseService.post(
      endpoint.value,
      {
        added: added.value.map(({ id, categoryId }) => ({ id, categoryId })),
        removed: removed.value,
        revision: state.value.revision,
      },
      {},
      { ...config, params: context },
    )
    if (current === sequence) {
      await load()
      success.value = true
    }
  } catch (exception) {
    if (current !== sequence) return
    uncertain.value = !exception?.response || exception.response.status === 409 || exception.response.status >= 500
    error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    saving.value = false
  }
}
watch(id, load, { immediate: true })
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="t('Subscription sessions in the category')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        type="tertiary-alternative-text"
        only-icon
        size="small"
        :disabled="saving"
        @click="navigate"
      />
    </SectionHeader>
    <Message
      v-if="error"
      severity="error"
      :closable="false"
      >{{ error }}</Message
    >
    <Message
      v-if="success"
      severity="success"
      :closable="false"
      >{{ t("Category update") }}</Message
    >
    <p
      v-if="loading"
      role="status"
    >
      {{ t("Loading...") }}
    </p>
    <BaseButton
      v-if="uncertain"
      :label="t('Refresh')"
      icon="refresh"
      type="primary-text"
      @click="load"
    />
    <template v-if="state">
      <BaseSelect
        id="session-category-select"
        :key="categorySelectKey"
        name="id_category"
        :model-value="String(id)"
        :label="t('Category name')"
        :options="categoryOptions"
        :disabled="saving || loading"
        class="w-full max-w-md"
        filter
        @change="changeCategory"
      />
      <Message
        v-if="!state.categories.length"
        severity="warn"
        :closable="false"
        >{{ t("You need to add a session category first") }}</Message
      >
      <template v-if="state.category">
        <Message
          v-if="state.protectedCount > 0"
          severity="warn"
          :closable="false"
          >{{ t("Protected session relationships are not editable.") }} ({{ state.protectedCount }})</Message
        >
        <div class="grid gap-4 lg:grid-cols-2">
          <section
            v-for="(panel, index) in panels"
            :key="panel.label"
            class="flex flex-col gap-3 rounded-lg border border-gray-20 p-4"
          >
            <div class="flex items-center justify-between gap-2">
              <h3 class="font-semibold">{{ t(panel.label) }}</h3>
              <span>{{ panel.items.length }}</span>
            </div>
            <BaseInputText
              :id="`session-category-filter-${index}`"
              v-model="filters[index]"
              :name="`filter_${index}`"
              :label="t('Search')"
              @update:model-value="marks[index] = []"
            />
            <select
              :id="`session-category-panel-${index}`"
              v-model="marks[index]"
              :name="index === 0 ? 'available_sessions' : 'assigned_sessions'"
              :aria-label="t(panel.label)"
              multiple
              size="15"
              class="form-control w-full"
              :disabled="!canEdit"
            >
              <option
                v-for="row in panel.items"
                :key="row.id"
                :value="row.id"
              >
                {{ row.title }}
              </option>
            </select>
            <div class="flex flex-wrap justify-end gap-2">
              <BaseButton
                :label="t('Select all')"
                type="primary-text"
                :disabled="!canEdit"
                @click="marks[index] = panel.items.map((row) => row.id)"
              />
              <BaseButton
                :label="t(index === 0 ? 'Add' : 'Remove')"
                :icon="index === 0 ? 'chevron-right' : 'chevron-left'"
                :disabled="!canEdit || !marks[index].length"
                @click="move(index)"
              />
            </div>
          </section>
        </div>
        <Message
          v-if="selected.length + state.protectedCount === 0 && dirty"
          severity="warn"
          :closable="false"
          >{{ t("Select category and sessions") }}</Message
        >
        <LayoutFormButtons>
          <BaseButton
            :label="t('Cancel')"
            icon="close"
            type="tertiary-alternative"
            :disabled="saving"
            @click="navigate"
          />
          <BaseButton
            id="session-category-assign-save"
            :label="t('Save')"
            icon="save"
            type="success"
            :disabled="!canEdit || !dirty || selected.length + state.protectedCount === 0"
            :is-loading="saving"
            @click="confirmSave"
          />
        </LayoutFormButtons>
      </template>
    </template>
  </div>
</template>
