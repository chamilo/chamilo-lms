<template>
  <form class="flex flex-col gap-5">
    <div class="grid gap-4 md:grid-cols-[1fr_auto] md:items-start">
      <BaseInputText
        id="event-title"
        v-model="item.title"
        :error-text="v$.item.title.$errors.map((error) => error.$message).join('<br>')"
        :is-invalid="v$.item.title.$error"
        :label="t('Title')"
      />

      <BaseColorPicker
        v-model="eventColor"
        :label="t('Color')"
      />
    </div>

    <div class="grid gap-4 md:grid-cols-2">
      <BaseCalendar
        id="calendar-start-date"
        v-model="item.startDate"
        :is-invalid="v$.item.startDate.$error"
        :label="t('Start date')"
        show-time
      />

      <BaseCalendar
        id="calendar-end-date"
        v-model="item.endDate"
        :is-invalid="v$.item.endDate.$error"
        :label="t('End date')"
        show-time
      />
    </div>

    <BaseTinyEditor
      v-model="item.content"
      :enable-translate-html="false"
      :full-page="false"
      :required="false"
      :title="t('Description')"
      compact-toolbar
      editor-id="calendar-event-content"
      :enable-image-map="false"
    />

    <BaseTextArea
      v-if="showComment"
      id="calendar-event-comment"
      v-model="item.comment"
      :label="t('Comment')"
      name="comment"
    />

    <Fieldset
      v-if="showAttachments"
      :legend="t('Attachments')"
    >
      <ul
        v-if="item.attachments?.length"
        class="mb-3 space-y-1 text-body-2"
      >
        <li
          v-for="attachment in item.attachments"
          :key="attachment.id"
          class="flex items-center gap-2"
        >
          <BaseIcon
            icon="attachment"
            size="small"
          />
          <span class="break-all">{{ attachment.filename }}</span>
          <BaseButton
            :label="t('Delete attachment')"
            icon="delete"
            only-icon
            size="small"
            type="danger-text"
            @click="confirmDeleteAttachment(attachment)"
          />
        </li>
      </ul>

      <BaseFileUploadMultiple
        v-model="item.attachmentFiles"
        :label="t('Add attachment')"
        name="attachments"
        type="success"
      />

      <!-- BaseTextArea gives its classes to the textarea, which would move it away from its label. -->
      <div
        v-if="item.attachmentFiles?.length"
        class="mt-4"
      >
        <BaseTextArea
          id="calendar-event-file-comment"
          v-model="item.fileComment"
          :label="t('File comment')"
          name="file_comment"
        />
      </div>
    </Fieldset>

    <BaseAdvancedSettingsButton
      v-if="showResourceLanguageAdvancedSettings"
      v-model="showAdvancedSettings"
      class="my-0"
    >
      <ResourceLanguageSelector
        id="calendar-event-language"
        v-model="item.language"
      />
    </BaseAdvancedSettingsButton>

    <BaseSelect
      v-if="showRoomField && roomOptions.length > 0"
      id="calendar-room"
      v-model="item.room"
      :allow-clear="true"
      :label="t('Room')"
      :options="roomOptions"
      :option-label="'name'"
      :option-value="'id'"
      name="room"
    />

    <RoomFloorPlanPicker
      v-if="showRoomField"
      v-model="item.room"
      :rooms="roomOptions"
    />

    <BaseSelect
      v-if="showCareerPromotionFields && normalizedCareerOptions.length > 0"
      id="calendar-career"
      v-model="item.career"
      :allow-clear="true"
      :label="t('Career')"
      :options="normalizedCareerOptions"
      :option-label="'name'"
      :option-value="'id'"
      name="career"
    />

    <BaseSelect
      v-if="showCareerPromotionFields && filteredPromotionOptions.length > 0"
      id="calendar-promotion"
      v-model="item.promotion"
      :allow-clear="true"
      :label="t('Promotion')"
      :options="filteredPromotionOptions"
      :option-label="'name'"
      :option-value="'id'"
      name="promotion"
    />

    <CalendarCourseRecipients
      v-if="showCourseRecipients"
      v-model="item"
    />

    <template v-if="showRepeat">
      <BaseCheckbox
        id="calendar-event-repeat"
        v-model="item.repeat"
        :label="t('Repeat event')"
        name="repeat"
      />

      <div
        v-if="item.repeat"
        class="grid gap-4 md:grid-cols-2"
      >
        <BaseSelect
          id="calendar-event-repeat-type"
          v-model="item.repeatType"
          :is-invalid="v$.item.repeatType.$error"
          :label="t('Repeat type')"
          :options="repeatTypeOptions"
          name="repeat_type"
          option-label="label"
          option-value="value"
        />

        <BaseCalendar
          id="calendar-event-repeat-end-date"
          v-model="item.repeatEndDate"
          :is-invalid="v$.item.repeatEndDate.$error"
          :label="t('Repeat end date')"
        />
      </div>
    </template>

    <BaseCheckbox
      v-if="showAddAnnouncement"
      id="calendar-event-add-announcement"
      v-model="item.addAnnouncement"
      :label="`${t('Add an announcement')} (${t('Send mail')})`"
      name="add_announcement"
    />

    <CalendarInvitations v-model="item" />

    <CalendarRemindersEditor
      v-if="!isGlobal"
      v-model="item"
    />

    <slot />
  </form>
</template>

<script setup>
import { computed, ref, watch, onMounted } from "vue"
import { useRoute } from "vue-router"
import { useVuelidate } from "@vuelidate/core"
import { required, requiredIf } from "@vuelidate/validators"
import { useI18n } from "vue-i18n"
import BaseInputText from "../basecomponents/BaseInputText.vue"
import BaseCalendar from "../basecomponents/BaseCalendar.vue"
import BaseSelect from "../basecomponents/BaseSelect.vue"
import BaseTinyEditor from "../basecomponents/BaseTinyEditor.vue"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseFileUploadMultiple from "../basecomponents/BaseFileUploadMultiple.vue"
import BaseIcon from "../basecomponents/BaseIcon.vue"
import BaseTextArea from "../basecomponents/BaseTextArea.vue"
import BaseCheckbox from "../basecomponents/BaseCheckbox.vue"
import BaseColorPicker from "../basecomponents/BaseColorPicker.vue"
import Fieldset from "primevue/fieldset"
import Color from "colorjs.io"
import { useConfirmation } from "../../composables/useConfirmation"
import BaseAdvancedSettingsButton from "../basecomponents/BaseAdvancedSettingsButton.vue"
import CalendarCourseRecipients from "./CalendarCourseRecipients.vue"
import CalendarInvitations from "./CalendarInvitations.vue"
import CalendarRemindersEditor from "./CalendarRemindersEditor.vue"
import ResourceLanguageSelector from "../resources/ResourceLanguageSelector.vue"
import { useResourceLanguageVisibility } from "../../composables/useResourceLanguageVisibility"
import roomService from "../../services/roomService"
import RoomFloorPlanPicker from "../room/RoomFloorPlanPicker.vue"
import baseService from "../../services/baseService"
import { useSecurityStore } from "../../store/securityStore"

const { t } = useI18n()
const route = useRoute()
const { resourceLanguageEnabled } = useResourceLanguageVisibility()

const roomOptions = ref([])
const showAdvancedSettings = ref(false)

function isResourceLanguageActive(language) {
  if (!language || "object" !== typeof language) {
    return false
  }

  if ("available" in language) {
    return true === language.available || 1 === language.available || "1" === language.available
  }

  if ("isAvailable" in language) {
    return true === language.isAvailable || 1 === language.isAvailable || "1" === language.isAvailable
  }

  if ("enabled" in language) {
    return true === language.enabled || 1 === language.enabled || "1" === language.enabled
  }

  return true
}

const showResourceLanguageAdvancedSettings = computed(() => {
  const languages = Array.isArray(window.languages) ? window.languages : []

  return resourceLanguageEnabled.value && languages.filter(isResourceLanguageActive).length > 1
})

const props = defineProps({
  values: {
    type: Object,
    required: true,
  },
  errors: {
    type: Object,
    default: () => ({}),
  },
  isGlobal: Boolean,
  allowCareerPromotionFields: {
    type: Boolean,
    default: false,
  },
  careerOptions: {
    type: Array,
    default: () => [],
  },
  promotionOptions: {
    type: Array,
    default: () => [],
  },
})

const item = computed(() => props.values)

const showRoomField = computed(() => {
  const contextType = getContextTypeFromRoute()

  return contextType !== "personal"
})

const securityStore = useSecurityStore()

// Teachers send a course event to selected users and groups; inside a group it belongs to that group.
const showCourseRecipients = computed(() => {
  const contextType = getContextTypeFromRoute()

  return ["course", "session"].includes(contextType) && !Number(route.query.gid ?? 0) && securityStore.isCurrentTeacher
})

// As in the legacy agenda, only course events have a comment.
const showComment = computed(() => Number(route.query.cid ?? 0) > 0)

// As in the legacy agenda, a new course event can be repeated until a given day.
const showRepeat = computed(() => !item.value?.["@id"] && Number(route.query.cid ?? 0) > 0)

const repeatTypeOptions = computed(() => [
  { label: t("Daily"), value: "daily" },
  { label: t("Weekly"), value: "weekly" },
  { label: t("Monthly, by date"), value: "monthlyByDate" },
  { label: t("Yearly"), value: "yearly" },
])

// As in the legacy agenda, teachers can also publish a new course event as an announcement.
const showAddAnnouncement = computed(
  () => !item.value?.["@id"] && Number(route.query.cid ?? 0) > 0 && securityStore.isCurrentTeacher,
)

// As in the legacy agenda, only course events have attachments.
const showAttachments = computed(() => Number(route.query.cid ?? 0) > 0)

const { requireConfirmation } = useConfirmation()

/**
 * Deletes a file attached to the event being edited.
 *
 * @param {{id: number, filename: string}} attachment
 */
function confirmDeleteAttachment(attachment) {
  const eventId = String(item.value["@id"] ?? "").match(/\d+$/)?.[0]

  requireConfirmation({
    message: t("Are you sure you want to delete this item?"),
    async accept() {
      await baseService.delete(`/api/calendar-events/${eventId}/attachments/${attachment.id}`)

      item.value.attachments = item.value.attachments.filter(({ id }) => id !== attachment.id)
    },
  })
}

const showCareerPromotionFields = computed(() => {
  return props.isGlobal && props.allowCareerPromotionFields
})

const normalizedCareerOptions = computed(() => {
  return props.careerOptions.map((career) => ({
    id: normalizeApiReference(career),
    name: career?.title ?? career?.name ?? "",
  }))
})

const normalizedPromotionOptions = computed(() => {
  return props.promotionOptions.map((promotion) => ({
    id: normalizeApiReference(promotion),
    name: promotion?.title ?? promotion?.name ?? "",
    career: normalizeRelatedCareerReference(promotion),
  }))
})

const filteredPromotionOptions = computed(() => {
  const selectedCareer = normalizeSelectedReference(item.value?.career)

  if (!selectedCareer) {
    return normalizedPromotionOptions.value
  }

  return normalizedPromotionOptions.value.filter((promotion) => {
    return !promotion.career || promotion.career === selectedCareer
  })
})

const rules = computed(() => ({
  item: {
    title: {
      required,
    },
    startDate: {
      required,
    },
    endDate: {
      required,
    },
    color: {
      required,
    },
    repeatType: {
      required: requiredIf(() => showRepeat.value && item.value?.repeat),
    },
    repeatEndDate: {
      required: requiredIf(() => showRepeat.value && item.value?.repeat),
    },
  },
}))

const v$ = useVuelidate(rules, { item })

// The event keeps its color as a hex string; BaseColorPicker works with a Color object.
const eventColor = computed({
  get: () => {
    try {
      return new Color(item.value?.color || "#4682B4")
    } catch {
      return new Color("#4682B4")
    }
  },
  set: (color) => {
    item.value.color = color.to("srgb").toString({ format: "hex", collapse: false })
  },
})

defineExpose({
  v$,
})

watch(
  () => item.value?.room,
  (room) => {
    if (room && typeof room === "object" && room["@id"]) {
      item.value.room = room["@id"]
    }
  },
  { immediate: true },
)

watch(
  () => item.value?.career,
  (career) => {
    if (career && typeof career === "object" && career["@id"]) {
      item.value.career = career["@id"]
    }
  },
  { immediate: true },
)

watch(
  () => item.value?.promotion,
  (promotion) => {
    if (promotion && typeof promotion === "object" && promotion["@id"]) {
      item.value.promotion = promotion["@id"]
    }
  },
  { immediate: true },
)

watch(
  () => item.value?.career,
  () => {
    if (!showCareerPromotionFields.value) {
      return
    }

    const selectedCareer = normalizeSelectedReference(item.value?.career)
    const selectedPromotionCareer = getPromotionCareerReference(item.value?.promotion)

    if (selectedCareer && selectedPromotionCareer && selectedPromotionCareer !== selectedCareer) {
      item.value.promotion = null
    }
  },
)

watch(
  () => showCareerPromotionFields.value,
  (visible) => {
    if (!visible) {
      item.value.career = null
      item.value.promotion = null
    }
  },
  { immediate: true },
)

function getContextTypeFromRoute() {
  if (route.query.type === "global") return "global"
  if (route.query.sid && route.query.sid !== "0") return "session"
  if (route.query.cid && (!route.query.sid || route.query.sid === "0")) return "course"
  return "personal"
}

function getDefaultColorByType(type) {
  const defaultColors = {
    global: "#FF0000",
    course: "#458B00",
    session: "#00496D",
    personal: "#4682B4",
  }

  return defaultColors[type] || defaultColors.personal
}

function normalizeApiReference(value) {
  if (!value) {
    return null
  }

  if (typeof value === "number") {
    return value
  }

  if (typeof value === "string") {
    return value
  }

  if (typeof value === "object" && value["@id"]) {
    return value["@id"]
  }

  if (typeof value === "object" && value.id) {
    return value.id
  }

  return null
}

function normalizeSelectedReference(value) {
  return normalizeApiReference(value)
}

function normalizeRelatedCareerReference(promotion) {
  if (!promotion) {
    return null
  }

  if (typeof promotion.career === "number") {
    return promotion.career
  }

  if (typeof promotion.career === "string") {
    return promotion.career
  }

  if (promotion.career && typeof promotion.career === "object" && promotion.career["@id"]) {
    return promotion.career["@id"]
  }

  if (promotion.career && typeof promotion.career === "object" && promotion.career.id) {
    return promotion.career.id
  }

  return null
}

function getPromotionCareerReference(value) {
  const selectedPromotionId = normalizeSelectedReference(value)

  if (!selectedPromotionId) {
    return null
  }

  const promotion = normalizedPromotionOptions.value.find((option) => option.id === selectedPromotionId)

  return promotion?.career ?? null
}

const HEX6 = /^#([0-9a-f]{6})$/i
const HEX3 = /^#([0-9a-f]{3})$/i

function toHex(c) {
  if (!c) return null

  const s = String(c).trim()

  if (HEX6.test(s)) return s.toUpperCase()

  const m3 = s.match(HEX3)
  if (m3) {
    const [r, g, b] = m3[1].toUpperCase().split("")
    return `#${r}${r}${g}${g}${b}${b}`
  }

  const rgb = s.match(/rgba?\s*\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})/i)
  if (rgb) {
    const r = Math.min(255, +rgb[1])
    const g = Math.min(255, +rgb[2])
    const b = Math.min(255, +rgb[3])

    return `#${r.toString(16).padStart(2, "0")}${g.toString(16).padStart(2, "0")}${b
      .toString(16)
      .padStart(2, "0")}`.toUpperCase()
  }

  const names = {
    YELLOW: "#FFFF00",
    BLUE: "#0000FF",
    RED: "#FF0000",
    GREEN: "#008000",
    STEELBLUE: "#4682B4",
    "STEEL BLUE": "#4682B4",
  }

  return names[s.toUpperCase()] || null
}

function ensureValidColor() {
  const normalized = toHex(item.value?.color)
  if (normalized) {
    item.value.color = normalized
    return
  }

  const type = getContextTypeFromRoute()
  item.value.color = getDefaultColorByType(type)
}

onMounted(async () => {
  ensureValidColor()

  if (showRoomField.value) {
    try {
      const hasRooms = await roomService.exists()
      if (hasRooms) {
        const { items } = await baseService.getCollection("/api/rooms")
        roomOptions.value = items.map((r) => {
          const branch = r.branch
          const branchTitle = branch && typeof branch === "object" ? branch.title : null
          const label = branchTitle ? `${branchTitle} - ${r.title}` : r.title
          return { name: label, id: r["@id"], branch: r.branch, roomMap: r.roomMap }
        })
      }
    } catch (e) {
      console.error("Failed to load rooms", e)
    }
  }
})

watch(
  () => item.value,
  () => {
    ensureValidColor()

    if (showRepeat.value && undefined === item.value.repeat) {
      item.value.repeat = false
    }

    if (showAttachments.value && !Array.isArray(item.value.attachmentFiles)) {
      item.value.attachmentFiles = []
    }
  },
  { immediate: true },
)
</script>
