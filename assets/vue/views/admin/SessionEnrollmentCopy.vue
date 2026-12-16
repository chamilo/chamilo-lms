<script setup>
import { computed, reactive, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useConfirmation } from "../../composables/useConfirmation"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import LayoutFormButtons from "../../components/layout/LayoutFormButtons.vue"
import Message from "primevue/message"
import baseService from "../../services/baseService"

const props = defineProps({
  sessionId: { type: Number, required: true },
  kind: { type: String, required: true },
  sessionTitle: { type: String, required: true },
  readOnly: { type: Boolean, default: false },
  active: { type: Boolean, default: false },
  wizard: { type: Boolean, default: false },
})
const emit = defineEmits(["back", "finish"])
const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const teachers = computed(() => props.kind === "teachers")
const endpoint = computed(() => `/admin/session-enrollment-copy/${props.sessionId}/${props.kind}`)
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const sides = ["source", "destination"]
const newPanel = () => ({
  query: "",
  appliedQuery: "",
  page: 1,
  items: [],
  hasMore: false,
  loading: false,
  loaded: false,
  error: "",
  selected: new Map(),
  sequence: 0,
})
const panels = reactive({ source: newPanel(), destination: newPanel() })
const saving = ref(false)
const uncertain = ref(false)
const error = ref("")
const result = ref(null)
const busy = computed(() => saving.value)
const dirty = computed(() => {
  if (panels.source.selected.size) return true
  const destinations = panels.destination.selected
  return destinations.size > 0 && (teachers.value || destinations.size !== 1 || !destinations.has(props.sessionId))
})
const ready = computed(() => sides.every((side) => panels[side].loaded && !panels[side].loading && !panels[side].error))

defineExpose({ busy, dirty, uncertain })

function panelTitle(side) {
  if (side === "source") return t("Source sessions")
  return t(teachers.value ? "Destination courses" : "Destination sessions")
}

function searchLabel(side) {
  return t(side === "destination" && teachers.value ? "Search courses" : "Search sessions")
}

async function load(side, targetPage = 1) {
  const panel = panels[side]
  const sequence = ++panel.sequence
  panel.loading = true
  panel.error = ""
  try {
    const response = await baseService.get(
      endpoint.value,
      { ...context, side, q: panel.appliedQuery, page: targetPage },
      config,
    )
    if (sequence !== panel.sequence) return
    if (!Array.isArray(response.items)) throw new Error("Invalid session copy response")
    panel.items = response.items
    panel.hasMore = response.hasMore
    panel.page = targetPage
    panel.loaded = true
  } catch (exception) {
    if (sequence !== panel.sequence) return
    panel.items = []
    panel.loaded = false
    panel.error = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    if (sequence === panel.sequence) panel.loading = false
  }
}

function search(side) {
  const panel = panels[side]
  panel.appliedQuery = panel.query.trim()
  return load(side)
}

function toggle(side, item, checked) {
  const selected = panels[side].selected
  if (checked && selected.size >= 200) return
  if (checked) selected.set(item.id, item)
  else selected.delete(item.id)
}

function confirmCopy() {
  if (
    !ready.value ||
    props.readOnly ||
    saving.value ||
    uncertain.value ||
    !sides.every((side) => panels[side].selected.size)
  )
    return
  const destinations = [...panels.destination.selected.values()].map((item) => item.label).join(", ")
  requireConfirmation({
    message: `${t(teachers.value ? "Copy trainers as teachers of the selected base courses? Existing course roles may change." : "Copy learners to the selected destination sessions?")} ${destinations}`,
    accept: submit,
  })
}

async function submit() {
  if (
    saving.value ||
    uncertain.value ||
    props.readOnly ||
    !props.active ||
    !ready.value ||
    !sides.every((side) => panels[side].selected.size)
  )
    return
  saving.value = true
  error.value = ""
  result.value = null
  try {
    result.value = await baseService.post(
      endpoint.value,
      {
        sourceIds: [...panels.source.selected.keys()],
        destinationIds: [...panels.destination.selected.keys()],
        confirmed: true,
      },
      {},
      { ...config, params: context },
    )
    sides.forEach((side) => panels[side].selected.clear())
    await Promise.all(sides.map((side) => load(side, panels[side].page)))
  } catch (exception) {
    uncertain.value =
      !exception?.response || exception.response.status >= 500 || Boolean(exception.response.data?.uncertain)
    error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    saving.value = false
  }
}

// The current session is the natural default for a learner copy. Other authorized destinations remain selectable.
if (!teachers.value && !props.readOnly) {
  panels.destination.selected.set(props.sessionId, { id: props.sessionId, label: props.sessionTitle })
}

watch(
  () => props.active,
  (active) => {
    if (active && !saving.value && !uncertain.value) {
      sides.forEach((side) => load(side, panels[side].page))
    }
  },
  { immediate: true },
)
</script>

<template>
  <div class="flex flex-col gap-4">
    <Message
      severity="info"
      :closable="false"
    >
      {{
        t(
          teachers
            ? "Copy course tutors from the source sessions as teachers of the selected base courses, not as session tutors."
            : "Copy learners from source sessions to destination sessions. Existing enrollments are preserved.",
        )
      }}
    </Message>
    <Message
      v-if="error"
      severity="error"
      :closable="false"
      >{{ error }}</Message
    >
    <div
      v-if="result"
      class="flex flex-col gap-3 rounded-lg border border-gray-20 p-4"
      role="status"
      data-testid="session-copy-results"
    >
      <h3 class="font-semibold">{{ t("Results") }}</h3>
      <div
        v-for="source in result.sources"
        :key="source.id"
      >
        <p class="font-medium">{{ t("Session") }}: {{ source.label }}</p>
        <p class="break-words text-sm">
          {{
            source.members.length
              ? source.members.map((member) => member.label).join(", ")
              : t("No users found in this source session.")
          }}
        </p>
      </div>
      <div
        v-for="destination in result.destinations"
        :key="destination.id"
        class="border-t border-gray-20 pt-2"
      >
        <p class="font-medium">{{ destination.label }}</p>
        <p class="text-sm">
          {{ t("Applied") }}: {{ destination.added }} · {{ t("Already enrolled") }}: {{ destination.existing }}
        </p>
        <p
          v-if="destination.skippedSource"
          class="text-sm"
        >
          {{ t("The destination was skipped as its own source.") }}
        </p>
      </div>
    </div>
    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
      <section
        v-for="side in sides"
        :key="side"
        class="min-w-0 overflow-hidden rounded-lg border border-gray-20 bg-white"
      >
        <div class="flex items-center justify-between gap-2 border-b border-gray-20 bg-gray-10 px-4 py-3 font-semibold">
          <span>{{ panelTitle(side) }}</span>
          <span class="text-sm font-normal">{{ panels[side].selected.size }} / 200</span>
        </div>
        <form
          class="flex items-start gap-2 border-b border-gray-20 p-3"
          @submit.prevent="search(side)"
        >
          <div class="min-w-0 flex-1">
            <BaseInputText
              :id="`session-copy-${kind}-${side}-search`"
              v-model="panels[side].query"
              :name="`${side}_query`"
              :label="searchLabel(side)"
              maxlength="150"
              :disabled="saving"
            />
          </div>
          <BaseButton
            :label="t('Search')"
            icon="search"
            type="primary"
            is-submit
            :disabled="panels[side].loading || saving"
          />
        </form>
        <Message
          v-if="panels[side].error"
          severity="error"
          :closable="false"
          >{{ panels[side].error }}</Message
        >
        <div
          class="h-64 overflow-y-auto p-2"
          :data-testid="`session-copy-${kind}-${side}`"
          :aria-busy="panels[side].loading"
        >
          <p
            v-if="panels[side].loading"
            class="p-3 text-sm"
            role="status"
          >
            {{ t("Loading...") }}
          </p>
          <p
            v-else-if="!panels[side].items.length"
            class="p-3 text-sm text-gray-70"
          >
            {{ t("No results found") }}
          </p>
          <div
            v-for="item in panels[side].items"
            :key="item.id"
            class="rounded-md border px-3 py-2"
            :class="
              panels[side].selected.has(item.id) ? 'border-primary bg-gray-10' : 'border-transparent hover:bg-gray-10'
            "
          >
            <BaseCheckbox
              :id="`session-copy-${kind}-${side}-${item.id}`"
              :name="`session-copy-${kind}-${side}-${item.id}`"
              :label="item.label"
              :model-value="panels[side].selected.has(item.id)"
              :disabled="
                saving ||
                uncertain ||
                readOnly ||
                panels[side].loading ||
                (!panels[side].selected.has(item.id) && panels[side].selected.size >= 200)
              "
              @update:model-value="toggle(side, item, $event)"
            />
          </div>
        </div>
        <div class="flex items-center justify-center gap-3 border-t border-gray-20 p-2 text-sm">
          <BaseButton
            :label="t('Previous')"
            icon="chevron-left"
            only-icon
            size="small"
            type="tertiary-alternative-text"
            :disabled="panels[side].page <= 1 || panels[side].loading || saving"
            @click="load(side, panels[side].page - 1)"
          />
          <span aria-live="polite">{{ t("Page") }} {{ panels[side].page }}</span>
          <BaseButton
            :label="t('Next')"
            icon="chevron-right"
            only-icon
            size="small"
            type="tertiary-alternative-text"
            :disabled="!panels[side].hasMore || panels[side].loading || saving"
            @click="load(side, panels[side].page + 1)"
          />
        </div>
        <div
          class="border-t border-gray-20 p-3"
          :data-testid="`session-copy-${kind}-${side}-selected`"
        >
          <div class="flex flex-wrap items-center justify-between gap-2">
            <span class="font-medium">{{
              t(side === "destination" && teachers ? "Selected courses" : "Selected sessions")
            }}</span>
            <BaseButton
              :label="t('Clear selection')"
              icon="close"
              only-icon
              size="small"
              type="tertiary-alternative-text"
              :disabled="saving || uncertain || !panels[side].selected.size"
              @click="panels[side].selected.clear()"
            />
          </div>
          <p
            v-if="!panels[side].selected.size"
            class="text-sm text-gray-70"
          >
            {{ t("No selection") }}
          </p>
          <div class="max-h-40 overflow-y-auto">
            <div
              v-for="item in panels[side].selected.values()"
              :key="item.id"
              class="flex items-center justify-between gap-2 py-1 text-sm"
            >
              <span class="min-w-0 break-words">{{ item.label }}</span>
              <BaseButton
                :label="t('Remove')"
                icon="close"
                only-icon
                size="small"
                type="tertiary-alternative-text"
                :disabled="saving || uncertain"
                @click="toggle(side, item, false)"
              />
            </div>
          </div>
        </div>
      </section>
    </div>
    <LayoutFormButtons>
      <BaseButton
        :label="t('Back')"
        icon="arrow-left"
        type="tertiary-alternative"
        :disabled="saving"
        @click="emit('back')"
      />
      <BaseButton
        :label="t(teachers ? 'Copy trainers to base courses' : 'Copy learners to sessions')"
        :name="`session_copy_${kind}_submit`"
        icon="check"
        type="success"
        :disabled="
          saving || uncertain || readOnly || !ready || !panels.source.selected.size || !panels.destination.selected.size
        "
        :is-loading="saving"
        @click="confirmCopy"
      />
      <BaseButton
        v-if="wizard"
        :label="t('Finish session creation')"
        icon="arrow-right"
        type="primary"
        :disabled="saving"
        @click="emit('finish')"
      />
    </LayoutFormButtons>
  </div>
</template>
