<script setup>
import { computed, ref, watch } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import LayoutFormButtons from "../../components/layout/LayoutFormButtons.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { requireConfirmation } = useConfirmation()
const positiveId = (value) =>
  typeof value === "string" && /^\d+$/.test(value) && Number.isSafeInteger(Number(value)) ? Number(value) : 0
const sessionId = computed(() => positiveId(route.query.id_session))
const userId = computed(() => positiveId(route.query.id_user))
const overview = computed(() => ({ name: "AdminSessionOverview", query: { id_session: String(sessionId.value) } }))
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const data = ref(null)
const blocked = ref([])
const loading = ref(false)
const saving = ref(false)
const uncertain = ref(false)
const error = ref("")
let sequence = 0
const blockedIds = computed(() => new Set(blocked.value))
const panels = computed(() => [
  {
    label: "Courses in this session",
    blocked: false,
    items: (data.value?.courses || []).filter((item) => !blockedIds.value.has(item.id)),
  },
  {
    label: "Unaccessible courses",
    blocked: true,
    items: (data.value?.courses || []).filter((item) => blockedIds.value.has(item.id)),
  },
])
const changed = computed(
  () => data.value?.courses.filter((item) => item.blocked !== blockedIds.value.has(item.id)) || [],
)
const dirty = computed(() => changed.value.length > 0)
const allBlocked = computed(
  () => Boolean(data.value?.courses.length) && blocked.value.length === data.value.courses.length,
)
const canEdit = computed(
  () => data.value && !data.value.readOnly && !loading.value && !saving.value && !uncertain.value,
)

async function load() {
  const current = ++sequence
  data.value = null
  blocked.value = []
  error.value = ""
  uncertain.value = false
  if (!sessionId.value || !userId.value) {
    error.value = t("Invalid selection.")
    return
  }
  loading.value = true
  try {
    const response = await baseService.get(
      `/admin/session-user-courses-data/${sessionId.value}/${userId.value}`,
      context,
      config,
    )
    if (current !== sequence) return
    if (!Array.isArray(response.courses)) throw new Error("Invalid session user courses response")
    data.value = response
    blocked.value = response.courses.filter((item) => item.blocked).map((item) => item.id)
  } catch (exception) {
    if (current !== sequence) return
    error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    if (current === sequence) loading.value = false
  }
}
function toggle(item) {
  if (!canEdit.value || item.protected) return
  blocked.value = blockedIds.value.has(item.id)
    ? blocked.value.filter((id) => id !== item.id)
    : [...blocked.value, item.id]
}
function navigate() {
  if (saving.value) return
  const destination = overview.value
  if (dirty.value)
    requireConfirmation({ message: t("Discard unsaved selections?"), accept: () => router.push(destination) })
  else router.push(destination)
}
function confirmSave() {
  if (!canEdit.value || !dirty.value || allBlocked.value) return
  const current = sequence
  requireConfirmation({
    message: t("Please confirm your choice"),
    accept: () => {
      if (current === sequence) save()
    },
  })
}
async function save() {
  if (!canEdit.value || !dirty.value || allBlocked.value) return
  const current = sequence
  const destination = overview.value
  saving.value = true
  error.value = ""
  try {
    await baseService.post(
      `/admin/session-overview-data/${sessionId.value}`,
      {
        action: "user-courses",
        id: userId.value,
        ids: [...blocked.value],
        revision: data.value.revision,
      },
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
watch([sessionId, userId], load, { immediate: true })
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="t('Edit session courses by user')"
      :show-student-view-button="false"
    >
      <BaseButton
        name="session_user_courses_back"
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
      @click="load"
    />
    <p
      v-if="loading"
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
          <p class="text-sm text-gray-70">{{ t("User") }}</p>
          <p class="font-semibold">{{ data.userLabel }}</p>
        </div>
      </div>
      <Message
        v-if="data.readOnly"
        severity="warn"
        :closable="false"
        >{{ t("Read-only view") }}</Message
      >
      <Message
        v-if="!data.courses.length"
        severity="warn"
        :closable="false"
        >{{ t("No course for this session") }}</Message
      >
      <div
        v-else
        class="grid gap-4 lg:grid-cols-2"
      >
        <section
          v-for="panel in panels"
          :key="panel.label"
          class="rounded-lg border border-gray-20"
        >
          <div class="flex justify-between border-b border-gray-20 bg-gray-10 p-3">
            <h3 class="font-semibold">{{ t(panel.label) }}</h3>
            <span>{{ panel.items.length }}</span>
          </div>
          <div class="h-80 overflow-y-auto p-2">
            <p
              v-if="!panel.items.length"
              class="p-3 text-sm"
            >
              {{ t("No selection") }}
            </p>
            <div
              v-for="item in panel.items"
              :key="item.id"
              class="flex items-center justify-between gap-2 border-b border-gray-20 p-3"
            >
              <span class="min-w-0 break-words">{{ item.label }}</span>
              <span
                v-if="item.protected"
                class="text-sm"
                >{{ t("Read-only view") }}</span
              >
              <BaseButton
                v-else
                :id="`session-user-course-${item.id}`"
                :label="t(panel.blocked ? 'Add' : 'Remove')"
                :icon="panel.blocked ? 'chevron-left' : 'chevron-right'"
                type="tertiary-alternative-text"
                only-icon
                size="small"
                :disabled="!canEdit"
                @click="toggle(item)"
              />
            </div>
          </div>
        </section>
      </div>
      <Message
        v-if="allBlocked"
        severity="warn"
        :closable="false"
        >{{ t("Maybe you want to delete the user, instead of unsubscribing him from all courses...?") }}</Message
      >
      <LayoutFormButtons>
        <BaseButton
          :label="t('Cancel')"
          icon="arrow-left"
          type="tertiary-alternative"
          :disabled="saving"
          @click="navigate"
        />
        <BaseButton
          name="session_user_courses_save"
          :label="t('Save')"
          icon="save"
          type="success"
          :disabled="!canEdit || !dirty || allBlocked"
          :is-loading="saving"
          @click="confirmSave"
        />
      </LayoutFormButtons>
    </template>
  </div>
</template>
