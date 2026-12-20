<template>
  <div
    v-if="course"
    id="course-home"
    class="course-home"
  >
    <div class="flex flex-col gap-4">
      <SectionHeader :title="course.title">
        <BaseButton
          v-if="isAllowedToEdit && courseIntroEl?.introduction?.iid"
          :label="t('Edit introduction')"
          class="grow-0"
          icon="edit"
          type="secondary"
          @click="courseIntroEl.goToCreateOrUpdate()"
        />

        <RoomFloorPlanViewer
          v-if="course?.id"
          :course-id="course.id"
          dialog-mode
        />

        <template v-if="hasCourseTMenuItems">
          <BaseButton
            :label="t('More actions')"
            icon="cog"
            only-icon
            popup-identifier="course-tmenu"
            type="secondary"
            @click="toggleCourseTMenu"
          />

          <BaseMenu
            id="course-tmenu"
            ref="courseTMenu"
            :model="courseItems"
          />
        </template>

        <BaseButton
          v-if="isAllowedToEdit"
          :label="t('Reporting')"
          :route="reportingRoute"
          icon="tracking"
          only-icon
          type="tertiary-alternative"
        />
      </SectionHeader>

      <p
        v-if="isAllowedToEdit && documentAutoLaunch === 1"
        class="text-sm text-gray-600"
      >
        {{
          t(
            "The document auto-launch feature configuration is enabled. Learners will be automatically redirected to document tool.",
          )
        }}
      </p>

      <p
        v-if="isAllowedToEdit && (exerciseAutoLaunch === 1 || exerciseAutoLaunch === 2)"
        class="text-sm text-gray-600"
      >
        {{ exerciseAutoLaunchMessage }}
      </p>

      <p
        v-if="isAllowedToEdit && (lpAutoLaunch === 1 || lpAutoLaunch === 2)"
        class="text-sm text-gray-600"
      >
        {{ lpAutoLaunchMessage }}
      </p>

      <p
        v-if="isAllowedToEdit && (forumAutoLaunch === 1 || forumAutoLaunch === 2)"
        class="text-sm text-gray-600"
      >
        {{
          t(
            "The forum's auto-launch setting is on. Students will be redirected to the forum tool when entering this course.",
          )
        }}
      </p>

      <LearnerCoachEntry
        v-if="
          securityStore.isAuthenticated &&
          isAiCourseAnalyzerEnabled &&
          courseSettingsStore.isSettingEnabled('student_success_self_service', 'ai_helpers')
        "
        :course-id="Number(course.id)"
        :session-id="Number(session?.id || 0)"
        :student-view="platformConfigStore.isStudentViewActive"
      />

      <CourseThematicProgress />

      <div
        class="course-home__layout"
        :class="[
          'course-home__layout--' + appliedIntroductionPosition,
          { 'course-home__layout--with-sequence': showCourseSequence },
        ]"
      >
        <div class="course-home__intro">
          <IntroductionPositionPicker
            v-if="isAllowedToEdit"
            v-model="introductionPosition"
            :disabled="isSavingIntroductionPosition"
            :error="introductionPositionError"
            @change="saveIntroductionPosition"
          />
          <CourseIntroduction ref="courseIntroEl" />
        </div>

        <div class="course-home__tools-area">
          <div
            v-if="isAllowedToEdit"
            class="section-header section-header--h6"
          >
            <h6 v-text="t('Tools')" />

            <div class="ms-auto">
              <BaseToggleButton
                :disabled="
                  isCourseLoading ||
                  courseToolsLoadError ||
                  isSorting ||
                  isCustomizing ||
                  !allowEditToolVisibilityInSession
                "
                :model-value="false"
                :off-label="t('Show all')"
                :on-label="t('Show all')"
                class="ms-auto"
                off-icon="eye-on"
                on-icon="eye-on"
                size="small"
                without-borders
                @click="onClickShowAll"
              />
              <BaseToggleButton
                :disabled="
                  isCourseLoading ||
                  courseToolsLoadError ||
                  isSorting ||
                  isCustomizing ||
                  !allowEditToolVisibilityInSession
                "
                :model-value="false"
                :off-label="t('Hide all')"
                :on-label="t('Hide all')"
                off-icon="eye-off"
                on-icon="eye-off"
                size="small"
                without-borders
                @click="onClickHideAll"
              />
              <BaseToggleButton
                v-model="isSorting"
                :disabled="isCourseLoading || courseToolsLoadError || isCustomizing"
                :off-label="t('Sort')"
                :on-label="t('Sort')"
                off-icon="swap-vertical"
                on-icon="swap-vertical"
                size="small"
                without-borders
              />
              <BaseToggleButton
                v-model="isCustomizing"
                :disabled="isCourseLoading || courseToolsLoadError || isSorting || !!session?.id"
                :off-label="t('Customize')"
                :on-label="t('Customize')"
                off-icon="customize"
                on-icon="customize"
                size="small"
                without-borders
              />
            </div>
          </div>

          <div
            v-if="courseToolsLoadError && !isCourseLoading"
            role="alert"
            class="flex items-center gap-3 py-3"
          >
            <span>{{ t("An error occurred") }}</span>
            <BaseButton
              :label="t('Try again')"
              type="secondary"
              @click="loadCourseTools(true, true)"
            />
          </div>

          <div
            v-if="isCourseLoading"
            aria-busy="true"
            class="course-home__tools"
          >
            <div
              v-for="item in COURSE_TOOL_SKELETON_COUNT"
              :key="`course-tool-skeleton-${item}`"
              aria-hidden="true"
              class="course-tool"
            >
              <Skeleton
                class="aspect-square"
                height="auto"
                width="7.5rem"
              />
              <Skeleton
                class="mt-2"
                height="1rem"
                width="5.5rem"
              />
            </div>
          </div>

          <div
            v-else
            id="course-tools"
            class="course-home__tools"
          >
            <CourseTool
              v-for="(tool, index) in toolsForDisplay"
              :key="'tool-' + index.toString()"
              :change-visibility="changeVisibility"
              :data-index="index"
              :data-tool="tool.title"
              :go-to-setting-course-tool="goToSettingCourseTool"
              :is-allowed-to-edit="isAllowedToEdit"
              :tool="tool"
              @customize="openCustomizeDialog"
            />

            <ShortCutList
              v-for="(shortcut, index) in shortcuts"
              :key="'shortcut-' + index.toString()"
              :change-visibility="changeVisibility"
              :shortcut="shortcut"
            />
          </div>
        </div>

        <div
          v-if="showCourseSequence"
          class="course-home__sequence"
        >
          <NextCourseSequence />
        </div>
      </div>

      <BaseDialog
        v-model:is-visible="showCustomizeDialog"
        :title="t('Customize')"
      >
        <form
          id="course-tool-customization-form"
          class="flex flex-col gap-4 min-w-[18rem]"
          @submit.prevent="saveToolCustomization"
        >
          <BaseInputText
            id="course-tool-custom-title"
            v-model="customToolTitle"
            name="title"
            :label="t('Name')"
            :disabled="isSavingCustomization"
            :required="true"
            maxlength="120"
          />
          <div>
            <label
              for="course-tool-custom-icon"
              class="mb-1 block text-sm font-medium"
              >{{ t("Icon") }}</label
            >
            <input
              id="course-tool-custom-icon"
              name="icon"
              type="file"
              accept=".svg,image/svg+xml"
              :disabled="isSavingCustomization"
              class="block w-full"
              @change="onCustomizeIconChange"
            />
            <p class="mt-1 text-xs text-gray-600">{{ t("SVG only (maximum 256 KB)") }}</p>
          </div>
          <p
            v-if="customizeError"
            role="alert"
            class="text-red-600 text-sm"
          >
            {{ customizeError }}
          </p>
        </form>
        <template #footer>
          <BaseButton
            :label="t('Save')"
            icon="save"
            :is-loading="isSavingCustomization"
            :disabled="isSavingCustomization || !customToolTitle.trim()"
            @click="saveToolCustomization"
          />
        </template>
      </BaseDialog>

      <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
        <div class="min-w-0">
          <PluginRegion region="footer_left" />
        </div>
        <div class="min-w-0">
          <PluginRegion region="footer_center" />
        </div>
        <div class="min-w-0">
          <PluginRegion region="footer_right" />
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, onMounted, provide, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import RoomFloorPlanViewer from "../../components/room/RoomFloorPlanViewer.vue"
import CourseTool from "../../components/course/CourseTool"
import ShortCutList from "../../components/course/ShortCutList.vue"
import Skeleton from "primevue/skeleton"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseDialog from "../../components/basecomponents/BaseDialog.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseMenu from "../../components/basecomponents/BaseMenu.vue"
import BaseToggleButton from "../../components/basecomponents/BaseToggleButton.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import Sortable from "sortablejs"
import { useIsAllowedToEdit } from "../../composables/userPermissions"
import { useCidReqStore } from "../../store/cidReq"
import { useSecurityStore } from "../../store/securityStore"
import { storeToRefs } from "pinia"
import courseService from "../../services/courseService"
import baseService from "../../services/baseService"
import CourseIntroduction from "../../components/course/CourseIntroduction.vue"
import IntroductionPositionPicker from "../../components/course/IntroductionPositionPicker.vue"
import { usePlatformConfig } from "../../store/platformConfig"
import { useCourseSettings } from "../../store/courseSettingStore"
import { useCourseHomeToolsStore } from "../../store/courseHomeToolsStore"
import NextCourseSequence from "../../components/course/NextCourseSequence.vue"
import courseSettingsService from "../../services/courseSettingsService"
import {
  INTRODUCTION_POSITION_DEFAULT,
  normalizeIntroductionPosition,
  resolveIntroductionLayout,
} from "../../utils/introductionPosition"
import CourseThematicProgress from "../../components/course/CourseThematicProgress.vue"
import LearnerCoachEntry from "../../components/studentSuccess/LearnerCoachEntry.vue"
import PluginRegion from "../../components/layout/PluginRegion.vue"
import { useStudentViewRefresh } from "../../composables/useStudentViewRefresh"

const { t } = useI18n()
const cidReqStore = useCidReqStore()
const securityStore = useSecurityStore()
const platformConfigStore = usePlatformConfig()
const courseHomeToolsStore = useCourseHomeToolsStore()
const { course, session } = storeToRefs(cidReqStore)
const { getSetting } = storeToRefs(platformConfigStore)

// Needed before the initial loadCourseTools() call below, to key its cache read/write.
const { isAllowedToEdit } = useIsAllowedToEdit()
const cacheRole = computed(() => (isAllowedToEdit.value ? "edit" : "view"))

const tools = ref([])
const shortcuts = ref([])

const courseIntroEl = ref(null)

const isCourseLoading = ref(true)
const courseToolsLoadError = ref(false)

let latestToolsRequestId = 0
let displayedToolsContext = null

const isSorting = ref(false)
const isCustomizing = ref(false)
const showCustomizeDialog = ref(false)
const selectedTool = ref(null)
const customToolTitle = ref("")
const customToolIcon = ref(null)
const customizeError = ref("")
const isSavingCustomization = ref(false)

function openCustomizeDialog(tool) {
  if (!isAllowedToEdit.value || session.value?.id || isSorting.value) return

  selectedTool.value = tool
  customToolTitle.value = tool.customTitle || t(tool.tool.titleToShow)
  customToolIcon.value = null
  customizeError.value = ""
  showCustomizeDialog.value = true
}

function onCustomizeIconChange(event) {
  customToolIcon.value = event.target.files?.[0] || null
}

async function saveToolCustomization() {
  if (!selectedTool.value || isSavingCustomization.value) return

  customizeError.value = ""
  isSavingCustomization.value = true

  try {
    const tool = selectedTool.value
    const displayTitle = tool.customTitle || t(tool.tool.titleToShow)
    const titleToSave =
      !tool.customTitle && customToolTitle.value.trim() === displayTitle ? tool.tool.title : customToolTitle.value
    const result = await courseService.customizeTool(course.value.id, tool.iid, titleToSave, customToolIcon.value)

    // Update only the edited tool, then refresh the role-scoped cache.
    tools.value = tools.value.map((item) =>
      item.iid === tool.iid ? { ...item, customTitle: result.customTitle, customIconUrl: result.customIconUrl } : item,
    )
    courseHomeToolsStore.setEntry(course.value.id, 0, cacheRole.value, {
      tools: tools.value,
      courseItems: courseItems.value,
    })
    courseHomeToolsStore.invalidate(course.value.id, 0, "view")
    showCustomizeDialog.value = false
  } catch (error) {
    customizeError.value = error?.response?.data?.detail || t("An error occurred")
  } finally {
    isSavingCustomization.value = false
  }
}

watch(
  () => session.value?.id,
  () => {
    isCustomizing.value = false
    showCustomizeDialog.value = false
  },
)

provide("isSorting", isSorting)
provide("isCustomizing", isCustomizing)

const courseItems = ref([])

const routerTools = [
  "document",
  "link",
  "glossary",
  "agenda",
  "student_publication",
  "course_homepage",
  "announcement",
  "attendance",
  "course_description",
  "course_progress",
  "dropbox",
  "forum",
  "gradebook",
  "group",
  "learnpath",
  "member",
  "notebook",
  "portfolio",
  "survey",
  "wiki",
]
const courseSettingsStore = useCourseSettings()

const introductionPosition = ref(INTRODUCTION_POSITION_DEFAULT)
const introductionPositionError = ref("")
const isSavingIntroductionPosition = ref(false)

watch(
  () => courseSettingsStore.getSetting("introduction_position"),
  (value) => {
    introductionPosition.value = normalizeIntroductionPosition(value)
  },
  { immediate: true },
)

async function saveIntroductionPosition(position) {
  const next = normalizeIntroductionPosition(position)
  const previous = normalizeIntroductionPosition(courseSettingsStore.getSetting("introduction_position"))

  introductionPositionError.value = ""
  introductionPosition.value = next
  isSavingIntroductionPosition.value = true

  try {
    const result = await courseSettingsService.saveIntroductionPosition(next, {
      cid: course.value.id,
      sid: session.value?.id || 0,
    })
    const saved = normalizeIntroductionPosition(result?.introduction_position ?? next)
    introductionPosition.value = saved
    courseSettingsStore.setSetting("introduction_position", saved)
  } catch (error) {
    introductionPosition.value = previous
    introductionPositionError.value = error?.response?.data?.detail || t("An error occurred")
  } finally {
    isSavingIntroductionPosition.value = false
  }
}

function getCourseSettingInt(variable) {
  return parseInt(courseSettingsStore.getSetting(variable), 10) || 0
}

const documentAutoLaunch = computed(() => getCourseSettingInt("enable_document_auto_launch"))
const exerciseAutoLaunch = computed(() => getCourseSettingInt("enable_exercise_auto_launch"))
const lpAutoLaunch = computed(() => getCourseSettingInt("enable_lp_auto_launch"))
const forumAutoLaunch = computed(() => getCourseSettingInt("enable_forum_auto_launch"))

const exerciseAutoLaunchMessage = computed(() => {
  if (exerciseAutoLaunch.value === 2) {
    return [t("The exercises auto-launch feature configuration is enabled"), t("Redirect to the exercises list")].join(
      " ",
    )
  }

  return t(
    "The exercises auto-launch feature configuration is enabled. Learners will be automatically redirected to the selected exercise.",
  )
})

const lpAutoLaunchMessage = computed(() => {
  if (lpAutoLaunch.value === 2) {
    return [t("The learning path auto-launch setting is ON"), t("Redirect to the learning paths list")].join(" ")
  }

  return t(
    "The learning path auto-launch setting is ON. When learners enter this course, they will be automatically redirected to the learning path marked as auto-launch.",
  )
})

const COURSE_TOOL_SKELETON_COUNT = 16
const TOOL_VISIBILITY_VISIBLE = 2

function normalizeToolNavigation(tool) {
  if (routerTools.includes(tool.tool?.title)) {
    tool.to = tool.url
  }

  return tool
}

function getToolVisibility(tool) {
  if (typeof tool?.visibility === "boolean") {
    return tool.visibility ? TOOL_VISIBILITY_VISIBLE : 0
  }

  return tool?.resourceNode?.resourceLinks?.[0]?.visibility
}

function isLearningPathTool(tool) {
  return tool?.title === "learnpath" || tool?.tool?.title === "learnpath"
}

function isCourseDescriptionTool(tool) {
  return tool?.title === "course_description" || tool?.tool?.title === "course_description"
}

function isCourseDescriptionToolEnabled() {
  const value = courseSettingsStore.getSetting("enabled", "course_description")

  if (value === null || value === undefined || value === "") {
    return true
  }

  return isSettingEnabled(value)
}

function isAnnouncementTool(tool) {
  return tool?.title === "announcement" || tool?.tool?.title === "announcement"
}

function isAnnouncementToolEnabled() {
  const value = courseSettingsStore.getSetting("enabled", "announcement")

  if (value === null || value === undefined || value === "") {
    return true
  }

  return isSettingEnabled(value)
}

function shouldShowInvisibleLearningPathTool(tool) {
  return isLearningPathTool(tool) && "true" === getSetting.value("lp.show_invisible_lp_in_course_home")
}

const toolsForDisplay = computed(() => {
  // Teachers/admins can see all tools (even hidden) to manage them.
  if (isAllowedToEdit.value) {
    return tools.value
  }

  // Learners must not see hidden tools, except the learning path tool when enabled by platform setting.
  return tools.value.filter((tool) => {
    if (getToolVisibility(tool) === TOOL_VISIBILITY_VISIBLE) {
      return true
    }

    return shouldShowInvisibleLearningPathTool(tool)
  })
})

const reportingRoute = computed(() => {
  const cid = course.value?.id
  if (!cid) return null

  return {
    name: "CourseReportingLearners",
    query: {
      cid,
      sid: session.value?.id || 0,
      gid: 0,
    },
  }
})

const aiCourseAnalyzerUrl = computed(() => {
  const cid = course.value?.id
  if (!cid) return null

  const sid = session.value?.id || 0

  return `/ai/course/${cid}/analyzer?cid=${cid}&sid=${sid}&gid=0`
})

function isSettingEnabled(value) {
  return value === true || value === "true" || value === 1 || value === "1"
}

const isAiCourseAnalyzerEnabled = computed(() => {
  return (
    isSettingEnabled(getSetting.value("ai_helpers.enable_ai_helpers")) &&
    courseSettingsStore.isSettingEnabled("course_analyser", "ai_helpers")
  )
})

/**
 * Load tools for the course, split admin tools into the cog menu
 * and keep the rest in the main tools grid.
 * This function is reused on initial load and when toggling student view.
 *
 * Reads/writes a short-lived cache (courseHomeToolsStore) so a mistaken tool click followed
 * by a breadcrumb-back doesn't re-fetch or re-show the skeleton. Pass force=true whenever the
 * data may have just changed server-side (bulk visibility change, student-view toggle).
 */
async function loadCourseTools(showSkeleton = true, force = false) {
  const courseId = course.value.id
  const sessionId = session.value?.id || 0
  const role = cacheRole.value
  const context = `${courseId}:${sessionId}:${role}`
  const requestId = ++latestToolsRequestId

  courseToolsLoadError.value = false

  if (!force) {
    const cached = courseHomeToolsStore.getFresh(courseId, sessionId, role)
    if (cached) {
      tools.value = cached.tools
      courseItems.value = cached.courseItems
      displayedToolsContext = context
      isCourseLoading.value = false
      return
    }
  }

  // Never keep teacher tools visible after switching to the learner context.
  if (displayedToolsContext !== context) {
    tools.value = []
    courseItems.value = []
    isCourseLoading.value = true
  } else if (showSkeleton) {
    isCourseLoading.value = true
  }

  const isCurrentRequest = () =>
    requestId === latestToolsRequestId &&
    course.value?.id === courseId &&
    (session.value?.id || 0) === sessionId &&
    cacheRole.value === role

  try {
    const cTools = await courseService.loadCTools(courseId, sessionId)
    if (!isCurrentRequest()) return

    const normalizedTools = cTools.map((rawTool) => {
      const tool = normalizeToolNavigation({ ...rawTool })

      // Convenience flag for UI states (e.g. customize mode)
      tool.isEnabled = getToolVisibility(tool) === TOOL_VISIBILITY_VISIBLE || shouldShowInvisibleLearningPathTool(tool)

      return tool
    })

    const adminMenuItems = []
    const regularTools = []

    normalizedTools.forEach((tool) => {
      if (isCourseDescriptionTool(tool) && !isCourseDescriptionToolEnabled()) {
        return
      }

      if (isAnnouncementTool(tool) && !isAnnouncementToolEnabled()) {
        return
      }

      if (tool.title === "tracking") {
        // Tracking/Reporting is shown as a dedicated icon in the header, not in the tools grid.
      } else if (tool.tool?.category === "admin") {
        adminMenuItems.push({
          label: t(tool.tool.titleToShow),
          url: tool.url,
        })
      } else {
        regularTools.push(tool)
      }
    })

    if (isAllowedToEdit.value && isAiCourseAnalyzerEnabled.value && aiCourseAnalyzerUrl.value) {
      adminMenuItems.push({
        label: t("AI analyzer"),
        icon: "mdi mdi-robot-outline",
        url: aiCourseAnalyzerUrl.value,
        target: "_blank",
      })
    }

    tools.value = regularTools
    courseItems.value = adminMenuItems
    displayedToolsContext = context
    courseHomeToolsStore.setEntry(courseId, sessionId, role, {
      tools: regularTools,
      courseItems: adminMenuItems,
    })
  } catch (error) {
    if (!isCurrentRequest()) return

    console.error("[CourseHome] Failed to load course tools", error)
    courseToolsLoadError.value = true
  } finally {
    if (isCurrentRequest()) {
      isCourseLoading.value = false
    }
  }
}

// Course edit permissions resolve asynchronously. If they change while a tools
// request is running, the previous response belongs to the wrong role and is
// discarded. Always load again for the new role, course or session context.
watch(
  [() => course.value?.id, () => session.value?.id || 0, cacheRole],
  ([courseId]) => {
    if (courseId) {
      void loadCourseTools(true)
    }
  },
  { immediate: true },
)

courseService
  .loadTools(course.value.id, session.value?.id)
  .then((data) => {
    shortcuts.value = data.shortcuts.map((shortcut) => {
      return {
        ...shortcut,
        customImageUrl: shortcut.customImageUrl || null,
      }
    })
  })
  .catch((error) => console.error(error))

const courseTMenu = ref(null)

const hasCourseTMenuItems = computed(() => {
  return isAllowedToEdit.value && Array.isArray(courseItems.value) && courseItems.value.length > 0
})

const toggleCourseTMenu = (event) => {
  if (!courseTMenu.value) {
    return
  }
  courseTMenu.value.toggle(event)
}

function goToSettingCourseTool(tool) {
  return "/course/" + course.value.id + "/settings/" + tool.tool.title + "?sid=" + session.value?.id
}

const setToolVisibility = (tool, visibility) => {
  tool.visibility = visibility === TOOL_VISIBILITY_VISIBLE

  if (tool.resourceNode?.resourceLinks?.[0]) {
    tool.resourceNode.resourceLinks[0].visibility = visibility
  }
}

async function changeVisibility(tool) {
  try {
    const data = await baseService.post(
      `/r/course_tool/links/${tool.resourceNode.id}/change_visibility?cid=${course.value.id}&sid=${session.value?.id}`,
    )
    setToolVisibility(tool, data.visibility)
    // Keep the short-lived cache in sync so a quick breadcrumb-back doesn't show the old visibility.
    courseHomeToolsStore.setEntry(course.value.id, session.value?.id || 0, cacheRole.value, {
      tools: tools.value,
      courseItems: courseItems.value,
    })
  } catch (error) {
    console.log(error)
  }
}

async function onClickShowAll() {
  try {
    await baseService.post(
      `/r/course_tool/links/change_visibility/show?cid=${course.value.id}&sid=${session.value?.id}`,
    )
    await loadCourseTools(false, true)
  } catch (error) {
    console.log(error)
  }
}

async function onClickHideAll() {
  try {
    await baseService.post(
      `/r/course_tool/links/change_visibility/hide?cid=${course.value.id}&sid=${session.value?.id}`,
    )
    await loadCourseTools(false, true)
  } catch (error) {
    console.log(error)
  }
}

// Sort behaviour
let sortable = null
watch(isSorting, (isSortingEnabled) => {
  if (isCourseLoading.value) {
    return
  }
  if (sortable === null) {
    const el = document.getElementById("course-tools")
    sortable = Sortable.create(el, {
      ghostClass: "invisible",
      chosenClass: "cursor-move",
      onSort: (event) => {
        updateDisplayOrder(event.item, event.newIndex)
      },
    })
  }

  sortable.option("disabled", !isSortingEnabled)
})

async function updateDisplayOrder(htmlItem, newIndex) {
  const toolTitle = htmlItem.dataset.tool
  const toolItem = tools.value.find((element) => element.title === toolTitle)

  if (!toolItem || !toolItem.iid) {
    console.error("[CourseHome] Tool item or iid missing", toolItem)
    return
  }

  // Send the updated values to the server
  await courseService.updateToolOrder(toolItem, newIndex, course.value.id, session.value?.id)
  // The reordered array only lives in the DOM (Sortable.js), not in tools.value, so the cached
  // snapshot can't be patched in place here — drop it and let the next load refetch instead.
  courseHomeToolsStore.invalidate(course.value.id, session.value?.id || 0, cacheRole.value)
}

async function enforceCourseLegalAgreement() {
  if (!course.value?.id || platformConfigStore.plugins?.courselegal?.enabled !== true) {
    return
  }

  try {
    const data = await courseService.checkCourseLegalPlugin(course.value.id, session.value?.id || 0)

    if (data?.required && !data?.accepted && data?.url) {
      window.location.href = data.url
    }
  } catch (error) {
    console.error("[CourseLegal] Failed to check course legal agreement", error)
  }
}

const showCourseSequence = computed(() => {
  return platformConfigStore.getSetting("course.resource_sequence_show_dependency_in_course_intro") === "true"
})

const appliedIntroductionPosition = computed(() => {
  return resolveIntroductionLayout(introductionPosition.value, {
    showSequence: showCourseSequence.value,
    isDesktop: true,
  })
})

onMounted(() => {
  enforceCourseLegalAgreement()
})

useStudentViewRefresh(() => loadCourseTools(false, true))

const allowEditToolVisibilityInSession = computed(() => {
  const isInASession = session.value?.id

  return isInASession ? "true" === getSetting.value("session.allow_edit_tool_visibility_in_session") : true
})
</script>

<style scoped>
.course-home__layout {
  display: grid;
  gap: 1.5rem;
  grid-template-columns: minmax(0, 1fr);
}

.course-home__intro {
  grid-area: intro;
  min-width: 0;
}

.course-home__tools-area {
  grid-area: tools;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 1rem;
}

.course-home__sequence {
  grid-area: sequence;
  min-width: 0;
}

.course-home__layout--above,
.course-home__layout--left,
.course-home__layout--right {
  grid-template-areas:
    "intro"
    "tools";
}

.course-home__layout--above.course-home__layout--with-sequence,
.course-home__layout--left.course-home__layout--with-sequence,
.course-home__layout--right.course-home__layout--with-sequence {
  grid-template-areas:
    "intro"
    "sequence"
    "tools";
}

.course-home__layout--below {
  grid-template-areas:
    "tools"
    "intro";
}

.course-home__layout--below.course-home__layout--with-sequence {
  grid-template-areas:
    "tools"
    "sequence"
    "intro";
}

@media (min-width: 1024px) {
  .course-home__layout--above.course-home__layout--with-sequence {
    grid-template-columns: minmax(0, 1fr) 20%;
    grid-template-areas:
      "intro sequence"
      "tools tools";
  }

  .course-home__layout--below.course-home__layout--with-sequence {
    grid-template-columns: minmax(0, 1fr) 20%;
    grid-template-areas:
      "tools sequence"
      "intro intro";
  }

  .course-home__layout--left {
    grid-template-columns: minmax(0, 1fr) minmax(0, 2fr);
    grid-template-areas: "intro tools";
  }

  .course-home__layout--left.course-home__layout--with-sequence {
    grid-template-columns: minmax(0, 1fr) minmax(0, 2fr) 20%;
    grid-template-areas: "intro tools sequence";
  }

  .course-home__layout--right {
    grid-template-columns: minmax(0, 2fr) minmax(0, 1fr);
    grid-template-areas: "tools intro";
  }

  .course-home__sequence {
    border-inline-start-width: 1px;
    padding-inline-start: 1rem;
  }
}
</style>
