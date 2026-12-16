<script setup>
import { computed, ref, watch } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseMultiSelect from "../../components/basecomponents/BaseMultiSelect.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import LayoutFormButtons from "../../components/layout/LayoutFormButtons.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { requireConfirmation } = useConfirmation()
function positiveId(value) {
  return typeof value === "string" && /^\d+$/.test(value) && Number.isSafeInteger(Number(value)) ? Number(value) : 0
}
const sessionId = computed(() => positiveId(route.query.id_session))
const courseId = computed(() => positiveId(route.query.course_id))
const overview = computed(() => ({ name: "AdminSessionOverview", query: { id_session: String(sessionId.value) } }))
const returnRoute = computed(() => ({
  ...overview.value,
  name: route.query.from === "course-list" ? "AdminSessionCourseList" : "AdminSessionOverview",
}))
const data = ref(null)
const roomId = ref(0)
const tutorIds = ref([])
const loading = ref(false)
const saving = ref(false)
const uncertain = ref(false)
const error = ref("")
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
let sequence = 0
const rooms = computed(() =>
  (data.value?.rooms || []).map((room) => ({ ...room, label: room.id === 0 ? t("No room") : room.label })),
)
const dirty = computed(
  () =>
    data.value &&
    (roomId.value !== data.value.roomId ||
      [...tutorIds.value].sort((a, b) => a - b).join(",") !== [...data.value.tutorIds].sort((a, b) => a - b).join(",")),
)

async function load() {
  const current = ++sequence
  data.value = null
  error.value = ""
  uncertain.value = false
  if (!sessionId.value || !courseId.value) {
    error.value = t("Invalid selection.")
    return
  }
  loading.value = true
  try {
    const response = await baseService.get(
      `/admin/session-course-edit-data/${sessionId.value}/${courseId.value}`,
      context,
      config,
    )
    if (current !== sequence) return
    if (!Array.isArray(response.tutors) || !Array.isArray(response.rooms))
      throw new Error("Invalid session course settings response")
    data.value = response
    roomId.value = response.roomId
    tutorIds.value = [...response.tutorIds]
  } catch (exception) {
    if (current !== sequence) return
    error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    if (current === sequence) loading.value = false
  }
}

function navigate(destination) {
  if (saving.value) return
  if (dirty.value) {
    requireConfirmation({ message: t("Discard unsaved selections?"), accept: () => router.push(destination) })
  } else {
    router.push(destination)
  }
}

async function save() {
  if (!data.value || data.value.readOnly || loading.value || saving.value || uncertain.value || !dirty.value) return
  const id = sessionId.value
  const course = courseId.value
  const destination = returnRoute.value
  saving.value = true
  error.value = ""
  try {
    await baseService.post(
      `/admin/session-overview-data/${id}`,
      {
        action: "edit-course",
        id: course,
        roomId: roomId.value,
        tutorIds: [...tutorIds.value],
        revision: data.value.revision,
      },
      {},
      { ...config, params: context },
    )
    if (id === sessionId.value && course === courseId.value) await router.push(destination)
  } catch (exception) {
    if (id !== sessionId.value || course !== courseId.value) return
    uncertain.value =
      !exception?.response ||
      exception.response.status >= 500 ||
      exception.response.status === 409 ||
      Boolean(exception.response.data?.uncertain)
    error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    saving.value = false
  }
}

watch([sessionId, courseId], load, { immediate: true })
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="t('Edit session course')"
      :show-student-view-button="false"
    >
      <BaseButton
        v-if="data"
        :label="t('Course')"
        :to-url="data.homeUrl"
        icon="home"
        type="primary-text"
        only-icon
        size="small"
      />
      <BaseButton
        :label="t('Session overview')"
        icon="list"
        type="primary-text"
        only-icon
        size="small"
        :disabled="saving"
        @click="navigate(overview)"
      />
      <BaseButton
        name="session_course_edit_back"
        :label="t('Back')"
        icon="back"
        type="tertiary-alternative-text"
        only-icon
        size="small"
        :disabled="saving"
        @click="navigate(returnRoute)"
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
      <form
        v-else
        class="flex flex-col gap-4"
        @submit.prevent="save"
      >
        <BaseSelect
          id="session-course-room"
          v-model="roomId"
          name="room_id"
          :label="t('Room')"
          :options="rooms"
          option-value="id"
          filter
          :disabled="saving || uncertain"
        />
        <BaseMultiSelect
          input-id="session-course-tutors"
          v-model="tutorIds"
          :label="t('Tutor name')"
          :options="data.tutors"
          option-label="label"
          option-value="id"
          filter
        />
        <div v-if="data.protectedTutors.length">
          <p class="font-semibold">{{ t("Read-only view") }} — {{ t("Tutor name") }}</p>
          <p
            v-for="tutor in data.protectedTutors"
            :key="tutor.id"
          >
            {{ tutor.label }}
          </p>
        </div>
        <LayoutFormButtons>
          <BaseButton
            :label="t('Cancel')"
            icon="arrow-left"
            type="tertiary-alternative"
            :disabled="saving"
            @click="navigate(returnRoute)"
          />
          <BaseButton
            name="session_course_edit_save"
            :label="t('Save')"
            icon="save"
            type="success"
            is-submit
            :is-loading="saving"
            :disabled="saving || uncertain || !dirty"
          />
        </LayoutFormButtons>
      </form>
      <div
        v-if="data.readOnly"
        class="flex flex-col gap-2"
      >
        <p>{{ t("Room") }}: {{ rooms.find((room) => room.id === data.roomId)?.label || "-" }}</p>
        <p>
          {{ t("Tutor name") }}:
          {{
            [...data.tutors.filter((tutor) => data.tutorIds.includes(tutor.id)), ...data.protectedTutors]
              .map((tutor) => tutor.label)
              .join(", ") || t("None")
          }}
        </p>
      </div>
    </template>
  </div>
</template>
