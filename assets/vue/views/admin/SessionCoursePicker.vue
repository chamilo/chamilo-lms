<script setup>
import { computed, ref, watch } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import LayoutFormButtons from "../../components/layout/LayoutFormButtons.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const props = defineProps({ kind: { type: String, required: true } })
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { requireConfirmation } = useConfirmation()
const positiveId = (value) =>
  typeof value === "string" && /^\d+$/.test(value) && Number.isSafeInteger(Number(value)) ? Number(value) : 0
const sessionId = computed(() => positiveId(route.query.id_session))
const courseId = computed(() => positiveId(route.query.course_id))
const skills = computed(() => props.kind === "skills")
const returnRoute = computed(() => ({
  name:
    route.query.from === "course-list"
      ? "AdminSessionCourseList"
      : route.query.from === "course-users"
        ? "AdminSessionCourseUsers"
        : "AdminSessionOverview",
  query: {
    id_session: String(sessionId.value),
    ...(route.query.from === "course-users"
      ? { course_id: String(courseId.value), from: route.query.parent === "course-list" ? "course-list" : undefined }
      : {}),
  },
}))
const endpoint = computed(() => `/admin/session-course-actions-data/${sessionId.value}/${courseId.value}/${props.kind}`)
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const data = ref(null)
const initial = ref([])
const selected = ref([])
const revision = ref("")
const loading = ref(false)
const saving = ref(false)
const uncertain = ref(false)
const error = ref("")
const query = ref("")
const applied = ref({})
const filters = ref({})
const offset = ref(0)
const showFilters = ref(false)
const withoutSession = ref(false)
const letter = ref("")
const pageSize = 50
let sequence = 0
const initialIds = computed(() => new Set(initial.value.map((item) => item.id)))
const selectedIds = computed(() => new Set(selected.value.map((item) => item.id)))
const added = computed(() => selected.value.filter((item) => !initialIds.value.has(item.id)))
const removed = computed(() => initial.value.filter((item) => !selectedIds.value.has(item.id)))
const available = computed(() => [
  ...removed.value.filter((item) => !data.value?.items.some((option) => option.id === item.id)),
  ...(data.value?.items || []),
])
const dirty = computed(() => Boolean(added.value.length || removed.value.length))
const canEdit = computed(
  () => data.value && !data.value.readOnly && !loading.value && !saving.value && !uncertain.value,
)
const letters = Array.from("ABCDEFGHIJKLMNOPQRSTUVWXYZ", (value) => ({ label: value, value }))
function normalize(items) {
  return items.map((item) => ({ ...item, id: Number(item.id) }))
}
async function load(reset = false) {
  const current = ++sequence
  if (!sessionId.value || !courseId.value) {
    error.value = t("Invalid selection.")
    return
  }
  loading.value = true
  error.value = ""
  try {
    const response = await baseService.get(
      endpoint.value,
      { ...context, ...applied.value, offset: offset.value, limit: pageSize },
      config,
    )
    if (current !== sequence) return
    if (!Array.isArray(response.items) || !Array.isArray(response.assigned))
      throw new Error("Invalid course selection response")
    if (reset || !data.value) {
      initial.value = normalize(response.assigned)
      selected.value = [...initial.value]
      revision.value = response.revision
      uncertain.value = false
    } else if (revision.value !== response.revision) {
      uncertain.value = true
      error.value = t("The selection has changed. Reload before saving.")
    }
    data.value = { ...response, items: normalize(response.items) }
  } catch (exception) {
    if (current === sequence) {
      error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
      uncertain.value = true
    }
  } finally {
    if (current === sequence) loading.value = false
  }
}
function search() {
  applied.value = {
    ...Object.fromEntries(
      Object.entries(filters.value).filter(([, value]) => typeof value === "string" && value !== "0"),
    ),
    q: query.value,
    letter: letter.value || "",
    withoutSession: withoutSession.value ? 1 : 0,
  }
  offset.value = 0
  load()
}
function page(delta) {
  offset.value += delta * pageSize
  load()
}
function toggle(item, checked) {
  if (!canEdit.value || item.protected) return
  if (checked && !selected.value.some((chosen) => chosen.id === item.id)) selected.value = [...selected.value, item]
  else if (!checked) selected.value = selected.value.filter((chosen) => chosen.id !== item.id)
}
function navigate() {
  if (saving.value) return
  if (dirty.value)
    requireConfirmation({ message: t("Discard unsaved selections?"), accept: () => router.push(returnRoute.value) })
  else router.push(returnRoute.value)
}
function resetSelection() {
  selected.value = [...initial.value]
}
function confirmSave() {
  if (!canEdit.value || !dirty.value) return
  const current = sequence
  requireConfirmation({
    message: `${t("Please confirm your choice")} — ${t("Add")}: ${added.value.length}, ${t("Remove")}: ${removed.value.length}`,
    accept: () => {
      if (current === sequence) save()
    },
  })
}
async function save() {
  if (!canEdit.value || !dirty.value) return
  const current = sequence
  const destination = returnRoute.value
  saving.value = true
  error.value = ""
  try {
    const payload = {
      action: skills.value ? "course-skills" : "course-enrollment",
      id: courseId.value,
      revision: revision.value,
    }
    if (skills.value) payload.ids = selected.value.map((item) => item.id)
    else {
      payload.added = added.value.map((item) => item.id)
      payload.removed = removed.value.map((item) => item.id)
    }
    await baseService.post(
      `/admin/session-overview-data/${sessionId.value}`,
      payload,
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
  [sessionId, courseId, () => props.kind],
  () => {
    data.value = null
    selected.value = []
    initial.value = []
    query.value = ""
    applied.value = {}
    offset.value = 0
    filters.value = {}
    letter.value = ""
    withoutSession.value = false
    uncertain.value = false
    load(true)
  },
  { immediate: true },
)
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="t(skills ? 'Add skills' : 'Subscribe users to this session')"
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
    <BaseButton
      v-if="uncertain"
      :label="t('Refresh')"
      icon="refresh"
      type="primary-text"
      @click="load(true)"
    />
    <p
      v-if="loading && !data"
      role="status"
    >
      {{ t("Loading...") }}
    </p>
    <template v-if="data">
      <div class="grid gap-3 rounded-lg border border-gray-20 bg-gray-10 p-4 md:grid-cols-2">
        <div>
          <p class="text-sm text-gray-70">{{ t("Session") }}</p>
          <p class="font-semibold">{{ data.sessionTitle }}</p>
        </div>
        <div>
          <p class="text-sm text-gray-70">{{ t("Course") }}</p>
          <p class="font-semibold">{{ data.courseTitle }}</p>
        </div>
      </div>
      <Message
        v-if="data.readOnly"
        severity="warn"
        :closable="false"
        >{{ t("Read-only view") }}</Message
      >
      <p
        v-if="!skills && data.limited"
        class="text-sm"
      >
        {{ t("Only users already subscribed to this session can be added.") }}
      </p>
      <div
        v-if="!skills"
        class="rounded-lg border border-gray-20 p-3"
      >
        <BaseButton
          :label="t('Filter users')"
          icon="search"
          type="primary-text"
          @click="showFilters = !showFilters"
        />
        <div
          v-if="showFilters"
          class="mt-3 grid gap-3 md:grid-cols-2"
        >
          <BaseSelect
            id="session-course-letter"
            v-model="letter"
            :label="t('First letter (last name)')"
            :options="[{ label: t('Select'), value: '' }, ...letters]"
            option-value="value"
          />
          <BaseCheckbox
            v-if="!data.limited"
            id="session-course-without-session"
            v-model="withoutSession"
            name="withoutSession"
            :label="t('Users without a session')"
          />
          <BaseSelect
            v-for="field in data.filters"
            :key="field.name"
            :id="field.name"
            v-model="filters[field.name]"
            :label="field.label"
            :options="[{ label: t('Select'), value: '0' }, ...field.options]"
            option-value="value"
            filter
          />
          <BaseButton
            :label="t('Filter')"
            icon="search"
            type="primary"
            :disabled="loading || saving"
            @click="search"
          />
        </div>
      </div>
      <div class="grid gap-4 lg:grid-cols-2">
        <section class="rounded-lg border border-gray-20">
          <h3 class="border-b border-gray-20 bg-gray-10 p-3 font-semibold">
            {{ t(skills ? "Available skills" : "Available users") }}
          </h3>
          <form
            class="flex items-center gap-2 p-3"
            @submit.prevent="search"
          >
            <div class="min-w-0 flex-1">
              <BaseInputText
                id="session-course-search"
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
              :disabled="loading || saving"
            />
          </form>
          <div
            class="h-80 overflow-y-auto p-2"
            :aria-busy="loading"
          >
            <p
              v-if="!available.length && !loading"
              class="p-3 text-sm"
            >
              {{ t("No results found") }}
            </p>
            <div
              v-for="item in available"
              :key="item.id"
              class="border-b border-gray-20 p-3"
            >
              <BaseCheckbox
                :id="`session-course-option-${item.id}`"
                :name="`session-course-option-${item.id}`"
                :label="item.label"
                :model-value="selectedIds.has(item.id)"
                :disabled="!canEdit"
                @update:model-value="toggle(item, $event)"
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
              :disabled="!offset || loading || saving"
              @click="page(-1)"
            />
            <span>{{ t("Page") }} {{ Math.floor(offset / pageSize) + 1 }}</span>
            <BaseButton
              :label="t('Next')"
              icon="chevron-right"
              type="tertiary-alternative-text"
              only-icon
              size="small"
              :disabled="offset + pageSize >= data.total || loading || saving"
              @click="page(1)"
            />
          </div>
        </section>
        <section class="rounded-lg border border-gray-20">
          <div class="flex justify-between border-b border-gray-20 bg-gray-10 p-3">
            <h3 class="font-semibold">{{ t(skills ? "Selected skills" : "Selected users") }}</h3>
            <span>{{ selected.length }}</span>
          </div>
          <div class="h-80 overflow-y-auto p-2">
            <p
              v-if="!selected.length"
              class="p-3 text-sm"
            >
              {{ t("No selection") }}
            </p>
            <div
              v-for="item in selected"
              :key="item.id"
              class="flex items-center justify-between gap-2 border-b border-gray-20 p-3"
            >
              <span class="min-w-0 break-words">{{ item.label }}</span>
              <BaseButton
                v-if="!item.protected"
                :label="t('Remove')"
                :id="`session-course-remove-${item.id}`"
                icon="close"
                type="tertiary-alternative-text"
                only-icon
                size="small"
                :disabled="!canEdit"
                @click="toggle(item, false)"
              />
              <span
                v-else
                class="text-sm"
                >{{ t("Read-only view") }}</span
              >
            </div>
          </div>
          <div class="flex justify-end border-t border-gray-20 p-2">
            <BaseButton
              :label="t('Reset')"
              icon="refresh"
              type="tertiary-alternative"
              :disabled="!canEdit || !dirty"
              @click="resetSelection"
            />
          </div>
        </section>
      </div>
      <Message
        v-if="!skills && (added.length > 200 || removed.length > 200)"
        severity="warn"
        :closable="false"
        >{{ t("Select at most 200 items per operation.") }}</Message
      >
      <p
        v-if="dirty"
        class="text-sm"
      >
        {{ t("Add") }}: {{ added.length }} · {{ t("Remove") }}: {{ removed.length }}
      </p>
      <LayoutFormButtons>
        <BaseButton
          :label="t('Cancel')"
          icon="arrow-left"
          type="tertiary-alternative"
          :disabled="saving"
          @click="navigate"
        />
        <BaseButton
          name="session_course_picker_save"
          :label="t('Save')"
          icon="save"
          type="success"
          :disabled="!canEdit || !dirty || (!skills && (added.length > 200 || removed.length > 200))"
          :is-loading="saving"
          @click="confirmSave"
        />
      </LayoutFormButtons>
    </template>
  </div>
</template>
