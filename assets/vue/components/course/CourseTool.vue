<template>
  <div class="course-tool">
    <BaseAppLink
      :aria-labelledby="`course-tool-${tool.iid}`"
      :class="cardCustomClass"
      :to="resolvedToolTo"
      :url="resolvedToolUrl"
      class="course-tool__link"
    >
      <svg
        class="course-tool__shadow"
        fill="none"
        viewBox="0 0 117 105"
        xmlns="http://www.w3.org/2000/svg"
      >
        <path
          class="fill-current"
          d="M104.167 20.2899C104.167 43.3465 116.11 59.1799 116.11 70.2899C116.11 81.3999 109.723 104.733 58.6133 104.733C7.50333 104.733 0 73.3432 0 61.1232C0 3.89987 104.167 -20.5435 104.167 20.2899Z"
        />
      </svg>

      <span
        v-if="tool.customIconUrl && !customIconLoadFailed"
        aria-hidden="true"
        class="course-tool__icon relative inline-block h-12 w-12"
      >
        <span
          :style="customIconStyle"
          class="absolute inset-0 block h-full w-full text-primary"
        />
      </span>
      <span
        v-else
        :class="tool.tool.icon + ' ' + iconCustomClass"
        aria-hidden="true"
        class="course-tool__icon mdi"
      />
    </BaseAppLink>

    <BaseAppLink
      :id="`course-tool-${tool.iid}`"
      :class="titleCustomClass"
      :to="resolvedToolTo"
      :url="resolvedToolUrl"
      class="course-tool__title"
    >
      {{ tool.customTitle || $t(tool.tool.titleToShow) }}
    </BaseAppLink>

    <div class="course-tool__options">
      <button
        v-if="
          isAllowedToEdit &&
          tool.allowChangeVisibility !== false &&
          !isSorting &&
          !isCustomizing &&
          (session?.id ? 'true' === getSetting('session.allow_edit_tool_visibility_in_session') : true)
        "
        @click="changeVisibility(tool)"
      >
        <BaseIcon
          v-if="isVisible"
          icon="eye-on"
        />
        <BaseIcon
          v-else
          class="text-gray-50"
          icon="eye-off"
        />
      </button>

      <button
        v-if="isAllowedToEdit && isCustomizing"
        type="button"
        :aria-label="$t('Edit') + ': ' + (tool.customTitle || $t(tool.tool.titleToShow))"
        @click="$emit('customize', tool)"
      >
        <BaseIcon
          icon="pencil"
          size="small"
        />
      </button>
    </div>
  </div>
</template>

<script setup>
import { computed, inject, onBeforeUnmount, ref, watch } from "vue"
import BaseIcon from "../basecomponents/BaseIcon.vue"
import { usePlatformConfig } from "../../store/platformConfig"
import { storeToRefs } from "pinia"
import { useCidReqStore } from "../../store/cidReq"

defineEmits(["customize"])

const platformConfigStore = usePlatformConfig()
const cidReqStore = useCidReqStore()

const { course, session } = storeToRefs(cidReqStore)
const { getSetting } = storeToRefs(platformConfigStore)

const isSorting = inject("isSorting")
const isCustomizing = inject("isCustomizing")

const customIconLoadFailed = ref(false)
const customIconObjectUrl = ref(null)

const props = defineProps({
  isAllowedToEdit: {
    type: Boolean,
    required: true,
  },
  tool: {
    type: Object,
    required: true,
  },
  changeVisibility: {
    type: Function,
    required: true,
  },
  goToSettingCourseTool: {
    type: Function,
    required: true,
  },
})

const cardCustomClass = computed(() => {
  if (!isVisible.value) {
    return "bg-primary-bgdisabled hover:bg-gray-25 border-primary-borderdisabled shadow-none "
  }
  if (isSorting.value) {
    return "border-2 border-dashed border-primary "
  }
  return ""
})
const iconCustomClass = computed(() => {
  if (!isVisible.value) {
    return "bg-gradient-to-b from-gray-50 to-gray-25 "
  }
  return "bg-primary-bgdisabled "
})
const titleCustomClass = computed(() => {
  if (!isVisible.value) {
    return "text-gray-90 "
  }
  return ""
})

function getCourseResourceNodeId() {
  return Number(cidReqStore.course?.resourceNode?.id) || Number(course.value?.resourceNode?.id) || 0
}

const isExerciseTool = computed(() => {
  const values = [
    props.tool?.title,
    props.tool?.titleToShow,
    props.tool?.name,
    props.tool?.tool?.title,
    props.tool?.tool?.titleToShow,
    props.tool?.tool?.name,
    props.tool?.url,
  ]
    .filter(Boolean)
    .join(" ")
    .toLowerCase()

  return (
    values.includes("quiz") ||
    values.includes("exercise/exercise.php") ||
    values.includes("/main/exercise/exercise.php") ||
    values.includes("tests") ||
    values.includes("exercises")
  )
})

const exerciseToolRoute = computed(() => {
  if (!isExerciseTool.value) {
    return null
  }

  const nodeId = getCourseResourceNodeId()
  const courseId = Number(course.value?.id) || Number(cidReqStore.course?.id) || 0

  if (nodeId <= 0 || courseId <= 0) {
    return null
  }

  return {
    name: "ExerciseList",
    params: { node: nodeId },
    query: {
      cid: courseId,
      sid: Number(session.value?.id) || 0,
      gid: 0,
    },
  }
})

const resolvedToolTo = computed(() => {
  return exerciseToolRoute.value || props.tool.to || null
})

const resolvedToolUrl = computed(() => {
  return resolvedToolTo.value ? null : props.tool.url || null
})

const customIconStyle = computed(() => {
  if (!customIconObjectUrl.value) return {}
  const url = customIconObjectUrl.value
  return {
    backgroundColor: "currentColor",
    maskImage: `url("${url}")`,
    WebkitMaskImage: `url("${url}")`,
    maskMode: "alpha",
    maskRepeat: "no-repeat",
    WebkitMaskRepeat: "no-repeat",
    maskPosition: "center",
    WebkitMaskPosition: "center",
    maskSize: "contain",
    WebkitMaskSize: "contain",
  }
})

// The icon is downloaded once and both uses of it read the local copy: an <img> plus a CSS mask on the
// same URL made the browser download each custom icon twice. The failed download replaces the
// <img> error event, so the tool falls back to its standard icon as before.
let customIconRequest = 0

function releaseCustomIcon() {
  if (customIconObjectUrl.value) {
    URL.revokeObjectURL(customIconObjectUrl.value)
    customIconObjectUrl.value = null
  }
}

async function loadCustomIcon(url) {
  const request = ++customIconRequest
  releaseCustomIcon()
  customIconLoadFailed.value = false

  if (!url) {
    return
  }

  try {
    const response = await fetch(url, { credentials: "same-origin" })
    if (!response.ok) {
      throw new Error(`Custom icon answered ${response.status}`)
    }
    const objectUrl = URL.createObjectURL(await response.blob())
    if (request !== customIconRequest) {
      URL.revokeObjectURL(objectUrl)

      return
    }
    customIconObjectUrl.value = objectUrl
  } catch {
    if (request === customIconRequest) {
      customIconLoadFailed.value = true
    }
  }
}

watch(() => props.tool.customIconUrl, loadCustomIcon, { immediate: true })

onBeforeUnmount(() => {
  customIconRequest++
  releaseCustomIcon()
})

const isVisible = computed(() => {
  if (typeof props.tool.visibility === "boolean") {
    return props.tool.visibility
  }

  return props.tool.resourceNode?.resourceLinks?.[0]?.visibility === 2
})
</script>
