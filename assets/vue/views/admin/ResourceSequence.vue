<script setup>
import { computed, ref, watch } from "vue"
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import Column from "primevue/column"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const props = defineProps({ type: { type: Number, required: true } })
const { t } = useI18n()
const router = useRouter()
const { requireConfirmation } = useConfirmation()
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const endpoint = computed(() => `/admin/resource-sequence-data/${props.type}`)
const sequences = ref([])
const resources = ref([])
const canCreateEmpty = ref(false)
const newTitle = ref("")
const selection = ref(null)
const draft = ref(null)
const original = ref("")
const referenceChoice = ref(null)
const reference = ref(null)
const requirement = ref(null)
const history = ref([])
const loading = ref(false)
const saving = ref(false)
const error = ref("")
const success = ref("")
const uncertain = ref(false)
const locked = computed(() => loading.value || saving.value || uncertain.value)
const dirty = computed(() => draft.value !== null && snapshot() !== original.value)
const labels = computed(() => new Map(resources.value.map((item) => [item.value, item.label])))
const resourceLabel = (id) => labels.value.get(id) || `#${id}`
const incoming = computed(() => (draft.value?.edges || []).filter((edge) => edge[1] === reference.value))
const outgoing = computed(() => (draft.value?.edges || []).filter((edge) => edge[0] === reference.value))
const eligible = computed(() =>
  resources.value.filter(
    (item) => item.value !== reference.value && !incoming.value.some((edge) => edge[0] === item.value),
  ),
)
const rows = computed(() =>
  (draft.value?.edges || []).map(([from, to]) => ({
    from,
    to,
    key: `${from}-${to}`,
    requirement: resourceLabel(from),
    dependent: resourceLabel(to),
  })),
)
const isolated = computed(() =>
  (draft.value?.nodes || []).filter((id) => !draft.value.edges.some((edge) => edge.includes(id))),
)
const canSave = computed(
  () => draft.value && dirty.value && !locked.value && (canCreateEmpty.value || draft.value.nodes.length > 0),
)
let generation = 0

function snapshot() {
  return JSON.stringify(draft.value)
}
function report(exception) {
  error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
}
function clearEditor() {
  selection.value = null
  draft.value = null
  original.value = ""
  history.value = []
  referenceChoice.value = null
  reference.value = null
  requirement.value = null
}
function setDraft(data) {
  draft.value = { ...data, nodes: [...data.nodes], edges: data.edges.map((edge) => [...edge]) }
  original.value = snapshot()
  selection.value = data.id || null
  reference.value = data.nodes[0] || null
  referenceChoice.value = reference.value
  requirement.value = null
  history.value = []
}
async function load(id = null) {
  const token = ++generation
  const url = endpoint.value
  loading.value = true
  uncertain.value = false
  error.value = ""
  success.value = ""
  clearEditor()
  try {
    const result = await baseService.get(url, context, config)
    if (token !== generation) return
    sequences.value = result.items
    resources.value = result.resources
    canCreateEmpty.value = result.canCreateEmpty
    if (id && sequences.value.some((item) => item.value === id)) {
      const data = await baseService.get(`${url}/${id}`, context, config)
      if (token === generation) setDraft(data)
    }
  } catch (exception) {
    if (token === generation) report(exception)
  } finally {
    if (token === generation) loading.value = false
  }
}
function afterDiscard(callback) {
  if (locked.value) return
  if (dirty.value) requireConfirmation({ message: t("Discard unsaved selections?"), accept: callback })
  else callback()
}
function chooseSequence(id) {
  if (id === selection.value) return
  afterDiscard(() => load(id))
}
function createDraft() {
  const title = newTitle.value.trim()
  if (!title) return
  afterDiscard(() => {
    clearEditor()
    error.value = ""
    success.value = ""
    setDraft({ id: 0, title, nodes: [], edges: [], revision: null })
    original.value = ""
    newTitle.value = ""
  })
}
function useReference(id) {
  reference.value = id
  referenceChoice.value = id
  requirement.value = null
}
function remember() {
  history.value.push({ nodes: [...draft.value.nodes], edges: draft.value.edges.map((edge) => [...edge]) })
  if (history.value.length > 50) history.value.shift()
}
function hasPath(from, to) {
  const seen = new Set()
  const pending = [from]
  while (pending.length) {
    const current = pending.pop()
    if (current === to) return true
    if (seen.has(current)) continue
    seen.add(current)
    for (const edge of draft.value.edges) if (edge[0] === current) pending.push(edge[1])
  }
  return false
}
function addRequirement() {
  const from = requirement.value
  const to = reference.value
  if (!draft.value || !from || !to || !eligible.value.some((item) => item.value === from)) return
  if (hasPath(to, from)) {
    error.value = t("A sequence cannot contain circular requirements.")
    return
  }
  remember()
  draft.value.nodes = [...new Set([...draft.value.nodes, from, to])]
  draft.value.edges.push([from, to])
  requirement.value = null
  error.value = ""
}
function removeRequirement(from, to) {
  remember()
  draft.value.edges = draft.value.edges.filter((edge) => edge[0] !== from || edge[1] !== to)
  draft.value.nodes = draft.value.nodes.filter(
    (id) => (id !== from && id !== to) || draft.value.edges.some((edge) => edge.includes(id)),
  )
}
function removeIsolated(id) {
  remember()
  draft.value.nodes = draft.value.nodes.filter((node) => node !== id)
}
function undo() {
  const previous = history.value.pop()
  if (!previous) return
  draft.value.nodes = previous.nodes
  draft.value.edges = previous.edges
  error.value = ""
}
async function save() {
  if (!canSave.value) return
  saving.value = true
  error.value = ""
  success.value = ""
  try {
    const result = await baseService.post(
      `${endpoint.value}/${draft.value.id}`,
      draft.value,
      {},
      { ...config, params: context },
    )
    await load(result.id)
    if (!error.value) success.value = t("Saved.")
  } catch (exception) {
    report(exception)
    if (!exception?.response || exception.response.status >= 500 || exception.response.status === 409)
      uncertain.value = true
  } finally {
    saving.value = false
  }
}
function confirmDelete() {
  if (locked.value || !draft.value?.id || dirty.value) return
  requireConfirmation({
    message: `${t("Delete this sequence and its requirements?")}\n${draft.value.title}`,
    accept: async () => {
      saving.value = true
      error.value = ""
      try {
        await baseService.post(
          `${endpoint.value}/${draft.value.id}/delete`,
          { revision: draft.value.revision, confirmed: true },
          {},
          { ...config, params: context },
        )
        await load()
        if (!error.value) success.value = t("Deleted")
      } catch (exception) {
        report(exception)
        if (!exception?.response || exception.response.status >= 500 || exception.response.status === 409)
          uncertain.value = true
      } finally {
        saving.value = false
      }
    },
  })
}
function allowLeave(to) {
  if (saving.value) return false
  if (!dirty.value) return true
  requireConfirmation({
    message: t("Discard unsaved selections?"),
    accept: () => {
      clearEditor()
      router.push(to.fullPath)
    },
  })
  return false
}
onBeforeRouteLeave(allowLeave)
onBeforeRouteUpdate(allowLeave)
watch(
  () => props.type,
  () => {
    newTitle.value = ""
    sequences.value = []
    resources.value = []
    load()
  },
  { immediate: true },
)

// Topological levels for a compact, read-only preview. Existing circular graphs
// remain editable in the table; the preview must never hide their edges.
const diagram = computed(() => {
  const nodes = draft.value?.nodes || []
  const edges = draft.value?.edges || []
  const degrees = new Map(nodes.map((id) => [id, 0]))
  const levels = new Map(nodes.map((id) => [id, 0]))
  const adjacent = new Map(nodes.map((id) => [id, []]))
  for (const [from, to] of edges) {
    if (!degrees.has(from) || !degrees.has(to)) continue
    degrees.set(to, degrees.get(to) + 1)
    adjacent.get(from).push(to)
  }
  const ready = nodes.filter((id) => degrees.get(id) === 0)
  let visited = 0
  while (ready.length) {
    const id = ready.pop()
    visited++
    for (const to of adjacent.get(id)) {
      levels.set(to, Math.max(levels.get(to), levels.get(id) + 1))
      degrees.set(to, degrees.get(to) - 1)
      if (degrees.get(to) === 0) ready.push(to)
    }
  }
  const positions = new Map()
  const counts = new Map()
  let width = 340
  let height = 110
  for (const id of nodes) {
    const column = visited === nodes.length ? levels.get(id) : 0
    const row = counts.get(column) || 0
    counts.set(column, row + 1)
    const x = 20 + column * 260
    const y = 20 + row * 76
    positions.set(id, { x, y })
    width = Math.max(width, x + 240)
    height = Math.max(height, y + 70)
  }
  return {
    positions,
    width,
    height,
    nodes: nodes.map((id) => ({ id, ...positions.get(id) })),
    edges: edges
      .filter(([from, to]) => positions.has(from) && positions.has(to))
      .map(([from, to]) => ({ key: `${from}-${to}`, from: positions.get(from), to: positions.get(to) })),
  }
})
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="t('Resources sequencing')"
      :show-student-view-button="false"
    />
    <div class="flex flex-wrap gap-2">
      <BaseButton
        :label="t('Sessions')"
        :type="type === 2 ? 'primary' : 'tertiary-alternative'"
        @click="router.push({ name: 'AdminSessionResourceSequence' })"
      />
      <BaseButton
        :label="t('Courses')"
        :type="type === 1 ? 'primary' : 'tertiary-alternative'"
        @click="router.push({ name: 'AdminCourseResourceSequence' })"
      />
    </div>
    <Message
      severity="info"
      :closable="false"
      >{{
        t(
          "Only sequences whose resources are available in the current portal are shown. Saving or deleting a sequence can change learner access.",
        )
      }}</Message
    >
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
      >{{ success }}</Message
    >
    <BaseButton
      v-if="uncertain"
      :label="t('Refresh')"
      icon="refresh"
      @click="load(selection)"
    />
    <p
      v-if="loading"
      role="status"
    >
      {{ t("Loading") }}
    </p>
    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
      <form
        class="flex flex-col gap-2"
        @submit.prevent="createDraft"
      >
        <BaseInputText
          id="sequence-name"
          v-model="newTitle"
          name="sequenceName"
          :label="t('Sequence')"
          maxlength="255"
          :disabled="locked"
          required
        />
        <BaseButton
          :label="t('Add new sequence')"
          icon="plus"
          type="success"
          :disabled="locked || !newTitle.trim()"
          @click="createDraft"
        />
      </form>
      <div class="flex flex-col gap-2">
        <BaseSelect
          id="sequence-id"
          name="sequence"
          :model-value="selection"
          :options="sequences"
          :label="t('Sequence')"
          :disabled="locked"
          filter
          @update:model-value="chooseSequence"
        />
        <BaseButton
          :label="t('Delete')"
          icon="delete"
          type="danger"
          :disabled="locked || !draft?.id || dirty"
          @click="confirmDelete"
        />
      </div>
    </div>
    <template v-if="draft">
      <h2 class="text-lg font-semibold">{{ draft.title }}</h2>
      <Message
        v-if="!canCreateEmpty && !draft.nodes.length"
        severity="info"
        :closable="false"
        >{{ t("Select at least one resource for the sequence.") }}</Message
      >
      <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <div class="flex flex-col gap-2">
          <BaseSelect
            id="sequence-reference"
            v-model="referenceChoice"
            name="reference"
            :options="resources"
            :label="t(type === 2 ? 'Sessions' : 'Courses')"
            :disabled="locked"
            filter
          />
          <BaseButton
            :label="t('Use as reference')"
            :disabled="locked || !referenceChoice"
            @click="useReference(referenceChoice)"
          />
        </div>
        <div class="flex flex-col gap-2">
          <BaseSelect
            id="sequence-requirement"
            v-model="requirement"
            name="requirement"
            :options="eligible"
            :label="t('Requirements')"
            :disabled="locked || !reference"
            filter
          />
          <BaseButton
            :label="t('Set as a requirement')"
            icon="plus"
            type="success"
            :disabled="locked || !reference || !requirement"
            @click="addRequirement"
          />
        </div>
      </div>
      <section
        v-if="reference"
        class="flex flex-col gap-3 rounded border p-4"
      >
        <h3 class="font-semibold">{{ resourceLabel(reference) }}</h3>
        <div class="grid grid-cols-1 gap-3 lg:grid-cols-2">
          <div>
            <h4 class="mb-2 font-semibold">{{ t("Requirements") }}</h4>
            <p v-if="!incoming.length">{{ t("No results found") }}</p>
            <div
              v-for="[from, to] in incoming"
              :key="from"
              class="flex items-center justify-between gap-2"
            >
              <BaseButton
                :label="resourceLabel(from)"
                type="primary-text"
                :disabled="locked"
                @click="useReference(from)"
              />
              <BaseButton
                :label="t('Delete')"
                icon="delete"
                type="danger-text"
                only-icon
                :disabled="locked"
                @click="removeRequirement(from, to)"
              />
            </div>
          </div>
          <div>
            <h4 class="mb-2 font-semibold">{{ t("Dependencies") }}</h4>
            <p v-if="!outgoing.length">{{ t("No results found") }}</p>
            <div
              v-for="[from, to] in outgoing"
              :key="to"
              class="flex items-center justify-between gap-2"
            >
              <BaseButton
                :label="resourceLabel(to)"
                type="primary-text"
                :disabled="locked"
                @click="useReference(to)"
              />
              <BaseButton
                :label="t('Delete')"
                icon="delete"
                type="danger-text"
                only-icon
                :disabled="locked"
                @click="removeRequirement(from, to)"
              />
            </div>
          </div>
        </div>
      </section>
      <div class="flex flex-wrap justify-end gap-2">
        <BaseButton
          :label="t('Undo')"
          :disabled="locked || !history.length"
          type="tertiary-alternative"
          @click="undo"
        />
        <BaseButton
          :label="t('Cancel')"
          :disabled="locked || !dirty"
          type="tertiary-alternative"
          @click="afterDiscard(() => load(selection))"
        />
        <BaseButton
          :label="t('Save settings')"
          icon="save"
          type="success"
          :disabled="!canSave"
          :is-loading="saving"
          @click="save"
        />
      </div>
      <section
        v-if="draft.nodes.length"
        class="flex flex-col gap-3"
      >
        <h3 class="font-semibold">{{ t("Dependency tree graph") }}</h3>
        <div class="max-h-96 overflow-auto rounded border p-2">
          <svg
            :width="diagram.width"
            :height="diagram.height"
            role="img"
            :aria-label="t('Dependency tree graph')"
          >
            <defs>
              <marker
                id="sequence-arrow"
                markerWidth="8"
                markerHeight="8"
                refX="7"
                refY="4"
                orient="auto"
              >
                <path
                  d="M0 0 L8 4 L0 8 Z"
                  fill="currentColor"
                />
              </marker>
            </defs>
            <path
              v-for="edge in diagram.edges"
              :key="edge.key"
              :d="`M ${edge.from.x + 210} ${edge.from.y + 25} C ${edge.from.x + 240} ${edge.from.y + 25}, ${edge.to.x - 30} ${edge.to.y + 25}, ${edge.to.x - 2} ${edge.to.y + 25}`"
              fill="none"
              stroke="currentColor"
              marker-end="url(#sequence-arrow)"
            />
            <g
              v-for="node in diagram.nodes"
              :key="node.id"
              :transform="`translate(${node.x},${node.y})`"
            >
              <title>{{ resourceLabel(node.id) }}</title>
              <rect
                width="210"
                height="50"
                rx="6"
                class="fill-white dark:fill-gray-900"
                stroke="currentColor"
              />
              <text
                x="105"
                y="30"
                text-anchor="middle"
                class="fill-current text-xs"
              >
                {{
                  resourceLabel(node.id).length > 28
                    ? resourceLabel(node.id).slice(0, 25) + "…"
                    : resourceLabel(node.id)
                }}
              </text>
            </g>
          </svg>
        </div>
        <BaseTable
          :values="rows"
          data-key="key"
        >
          <Column
            field="requirement"
            :header="t('Requirements')"
            sortable
          />
          <Column
            field="dependent"
            :header="t('Dependencies')"
            sortable
          />
          <Column :header="t('Actions')">
            <template #body="{ data }">
              <BaseButton
                :label="t('Delete')"
                icon="delete"
                type="danger-text"
                only-icon
                :disabled="locked"
                @click="removeRequirement(data.from, data.to)"
              />
            </template>
          </Column>
        </BaseTable>
        <div
          v-for="id in isolated"
          :key="id"
          class="flex items-center gap-2"
        >
          <span>{{ resourceLabel(id) }}</span>
          <BaseButton
            :label="t('Delete')"
            icon="delete"
            type="danger-text"
            only-icon
            :disabled="locked"
            @click="removeIsolated(id)"
          />
        </div>
      </section>
    </template>
  </div>
</template>
