<template>
  <div
    id="learning_path_main"
    :class="[
      'lp-runtime-player',
      {
        'lp-view-collapsed': tocCollapsed,
        'lp-toc-hidden': runtime?.hideToc,
        'lp-runtime-impress-mode': isImpressMode,
        'lp-runtime-native': isNativeLearningPath,
      },
    ]"
  >
    <div
      v-if="isLoading && !runtime"
      class="lp-runtime-screen-state"
    >
      {{ t("Loading") }}…
    </div>

    <div
      v-else-if="errorMessage"
      class="lp-runtime-screen-state lp-runtime-screen-state--error flex flex-col items-center gap-4"
    >
      <BaseIcon
        icon="lock"
        size="big"
      />
      <p>{{ errorMessage }}</p>
      <BaseButton
        :label="t('Back to learning paths')"
        :route="{ name: 'LpList', query: route.query }"
        type="tertiary-alternative"
      />
    </div>

    <template v-else-if="runtime">
      <BaseButton
        v-if="isCStudioPreview"
        id="cstudio-preview-back-button"
        :disabled="isReturningToCStudio"
        :label="t('Back')"
        icon="arrow-left"
        type="tertiary-alternative"
        @click="returnToCStudio"
      />

      <div
        v-if="isReturningToCStudio"
        id="cstudio-preview-loading"
        aria-live="polite"
        role="status"
      >
        <span>{{ t("Loading") }}…</span>
      </div>

      <nav
        v-if="!isImpressMode"
        :class="[
          'lp-runtime-menu',
          `lp-runtime-menu--${runtime.menuLocation || 'left'}`,
          { 'lp-runtime-menu--middle': runtime.navigationInTheMiddle },
        ]"
      >
        <BaseButton
          id="lp-runtime-menu-toggle"
          :label="t('Options')"
          icon="menu"
          only-icon
          type="primary-alternative"
          @click="menuOpen = !menuOpen"
        />

        <div
          v-show="menuOpen"
          class="lp-runtime-menu-panel"
        >
          <a
            v-if="runtime.showHome"
            :href="runtimeHomeUrl"
            class="lp-runtime-menu-link"
            @click.prevent="leaveRuntime(runtimeHomeUrl)"
          >
            <BaseIcon
              :icon="isToolboxContent ? 'settings' : isCStudioContent ? 'learning-paths' : 'home'"
              size="small"
            />
            <span>{{ homeLabel }}</span>
          </a>

          <button
            v-if="runtime.canEdit && runtime.showReporting"
            class="lp-runtime-menu-link"
            type="button"
            @click="openRuntimeReporting"
          >
            <BaseIcon
              icon="tracking"
              size="small"
            />
            <span>{{ t("Reporting") }}</span>
          </button>

          <router-link
            v-if="runtime.canEdit && !isCStudioContent && !isToolboxContent"
            :to="builderRoute"
            class="lp-runtime-menu-link"
          >
            <BaseIcon
              icon="edit"
              size="small"
            />
            <span>{{ t("Edit") }}</span>
          </router-link>

          <router-link
            v-if="runtime.canEdit && !isToolboxContent"
            :to="settingsRoute"
            class="lp-runtime-menu-link"
          >
            <BaseIcon
              icon="settings"
              size="small"
            />
            <span>{{ t("Settings") }}</span>
          </router-link>
        </div>
      </nav>

      <aside
        v-if="!runtime.hideToc && !isImpressMode"
        id="learning_path_left_zone"
        :aria-hidden="tocCollapsed ? 'true' : 'false'"
        class="lp-runtime-sidebar"
      >
        <div class="lp-runtime-sidebar-inner">
          <div class="lp-runtime-info">
            <img
              v-if="shouldShowPreviewImage"
              :alt="runtime.title"
              :src="previewImageUrl"
              class="lp-runtime-preview"
              @error="handlePreviewImageError"
            />
            <div
              v-else
              :aria-label="runtime.title"
              class="lp-runtime-preview lp-runtime-preview-fallback"
              role="img"
            >
              <BaseIcon
                icon="learning-paths"
                size="large"
              />
            </div>

            <div
              v-if="runtime.author"
              class="lp-runtime-author"
            >
              {{ runtime.author }}
            </div>

            <progress
              :value="progressValue"
              class="lp-runtime-progress-track"
              max="100"
            />
            <div class="lp-runtime-progress-label">{{ progressValue }}% {{ t("Complete") }}</div>

            <div
              v-if="runtime.minimumTime > 0"
              class="lp-runtime-time"
            >
              <span>{{ t("Duration") }}</span>
              <strong>{{ formattedTotalTime }} / {{ formattedMinimumTime }}</strong>
            </div>
          </div>

          <div
            id="toc_id"
            class="lp-runtime-toc"
          >
            <div class="lp-runtime-toc-title">
              {{ runtime.title }}
            </div>

            <template
              v-for="item in visibleItems"
              :key="item.id"
            >
              <button
                v-if="item.isSection"
                :class="['lp-runtime-section', itemLevelClass(item.level)]"
                :disabled="!runtime.accordionToc || !item.hasChildren"
                type="button"
                @click="toggleSection(item.id)"
              >
                <span class="lp-runtime-item-main">
                  <BaseIcon
                    icon="folder-generic"
                    size="small"
                  />
                  <span class="lp-runtime-item-title">{{ item.title }}</span>
                </span>

                <BaseIcon
                  v-if="runtime.accordionToc && item.hasChildren"
                  :icon="sectionExpanded(item.id) ? 'arrow-up' : 'arrow-down'"
                  class="lp-runtime-section-chevron"
                  size="small"
                />
              </button>

              <button
                v-else
                :aria-current="Number(runtime.currentItemId) === Number(item.id) ? 'step' : undefined"
                :class="[
                  'lp-runtime-item',
                  itemLevelClass(item.level),
                  {
                    'lp-runtime-item--active': Number(runtime.currentItemId) === Number(item.id),
                    'lp-runtime-item--disabled': !item.available,
                  },
                ]"
                :disabled="!item.available || isChangingItem"
                type="button"
                @click="openItem(item.id)"
              >
                <span class="lp-runtime-item-main">
                  <BaseIcon
                    :icon="itemIcon(item.itemType)"
                    class="lp-runtime-item-type"
                    size="small"
                  />
                  <span class="lp-runtime-item-title">{{ item.title }}</span>
                </span>

                <BaseIcon
                  v-if="statusIcon(item)"
                  :icon="statusIcon(item)"
                  :class="statusClass(item)"
                  size="small"
                />
                <span
                  v-else
                  class="lp-runtime-status-placeholder"
                />
              </button>
            </template>
          </div>
        </div>
      </aside>

      <div
        v-if="!runtime.hideToc && !isImpressMode"
        :class="['lp-runtime-collapse', { 'lp-runtime-collapse--closed': tocCollapsed }]"
      >
        <BaseButton
          id="lp-runtime-collapse-button"
          :icon="tocCollapsed ? 'arrow-right' : 'arrow-left'"
          :label="tocCollapsed ? t('Expand') : t('Collapse')"
          only-icon
          type="primary-alternative"
          @click="toggleToc"
        />
      </div>

      <main
        id="learning_path_right_zone"
        :class="[
          'lp-runtime-content',
          {
            'lp-runtime-content--impress': isImpressMode,
            'lp-runtime-content--reporting': isReportingMode,
            'lp-runtime-content--toolbox-preview': isToolboxTeacherPreview && !isReportingMode,
          },
        ]"
      >
        <div
          v-if="isToolboxTeacherPreview && !isReportingMode"
          class="lp-toolbox-preview-notice"
          role="status"
        >
          <BaseIcon
            icon="information"
            size="small"
          />
          <div>
            <strong>{{ t("Preview mode") }}</strong>
            <span>— {{ t("Progress and score are not saved in preview mode.") }}</span>
          </div>
        </div>

        <div
          v-if="!isReportingMode && !isImpressMode && !runtime.hideArrowNavigation && !isCStudioContent"
          class="lp-runtime-navigation"
        >
          <BaseButton
            id="lp-runtime-navigation-previous"
            :disabled="!runtime.previousItemId || isChangingItem"
            :label="t('Previous')"
            icon="arrow-left"
            only-icon
            type="primary"
            @click="openItem(runtime.previousItemId)"
          />
          <BaseButton
            id="lp-runtime-navigation-next"
            :disabled="!runtime.nextItemId || isChangingItem"
            :label="t('Next')"
            icon="arrow-right"
            only-icon
            type="primary"
            @click="openItem(runtime.nextItemId)"
          />
        </div>

        <a
          v-if="
            !isReportingMode &&
            !isImpressMode &&
            !isCStudioContent &&
            !isToolboxContent &&
            progressValue >= 100 &&
            runtime.nextLearningPathUrl
          "
          :href="runtime.nextLearningPathUrl"
          :title="runtime.nextLearningPathTitle"
          class="lp-runtime-next-learning-path"
        >
          {{ t("Next") }}
          <BaseIcon
            icon="arrow-right"
            size="small"
          />
        </a>

        <div
          v-if="!isReportingMode && runtime.audioUrl"
          class="lp-runtime-audio"
        >
          <p
            v-if="runtime.audioTitle?.startsWith('ai-narration-lp-')"
            class="px-2 text-sm text-gray-50"
          >
            {{ t("AI-generated narration") }}
          </p>
          <audio
            :key="`${runtime.currentItemId}-${runtime.audioUrl}`"
            :aria-label="runtime.audioTitle || t('Audio')"
            :autoplay="Boolean(runtime.audioAutoplay)"
            controls
            preload="metadata"
            :src="runtime.audioUrl"
          />
        </div>

        <LpReporting
          v-if="isReportingMode"
          embedded
          @close="closeRuntimeReporting"
        />

        <LpImpressRuntime
          v-else-if="isImpressMode"
          :iframe-loading="iframeLoading"
          :iframe-reload-key="iframeReloadKey"
          :is-changing-item="isChangingItem"
          :resume-at-current="Number(runtime.currentAttempt || 0) > 0"
          :runtime="runtime"
          @active-change="handleImpressActiveChange"
          @iframe-load="handleIframeLoad"
          @media-load="handleMediaLoad"
          @open-item="openItem"
          @video-ended="handleVideoEnded"
          @video-playing="hideVideoNextOverlay"
          @video-bookmark-change="handleVideoBookmarkChange"
        />

        <div
          v-else
          :key="contentStageKey"
          :class="{ 'lp-runtime-content-stage--manual-validation': isManualValidationItem }"
          class="lp-runtime-content-stage"
        >
          <div
            v-if="isChangingItem || iframeLoading"
            class="lp-runtime-loader"
          >
            {{ t("Loading") }}…
          </div>

          <LpFinalItem
            v-if="isFinalItem"
            :data="runtime.finalItem"
            class="h-full overflow-y-auto"
          />

          <div
            v-else-if="runtime.externalLinkRequiresNewTab && runtime.externalLinkOpenUrl"
            class="lp-runtime-external-link-fallback"
          >
            <BaseIcon
              icon="link"
              size="large"
            />
            <strong>{{ t("This link cannot be displayed inside the learning path.") }}</strong>
            <p>{{ t("Open it in a new tab to view the page.") }}</p>
            <a
              :href="runtime.externalLinkOpenUrl"
              class="lp-runtime-external-link-open"
              rel="noopener noreferrer"
              target="_blank"
            >
              {{ t("Open in a new tab") }}
            </a>
          </div>

          <video
            v-else-if="runtime.contentUrl && isVideoItem"
            ref="runtimeVideo"
            :src="runtime.contentUrl"
            :title="currentItem?.title || runtime.title"
            class="lp-runtime-video"
            controls
            playsinline
            preload="metadata"
            @loadedmetadata="handleMediaLoad"
            @ended="handleVideoEnded"
            @play="hideVideoNextOverlay"
            @seeking="hideVideoNextOverlay"
            @pause="handleVideoBookmarkChange"
            @seeked="handleVideoBookmarkChange"
          />

          <iframe
            v-else-if="activeContentUrl"
            ref="contentFrame"
            :src="activeContentUrl"
            :title="currentItem?.title || runtime.title"
            :sandbox="isToolboxContent || isToolboxItem ? toolboxSandbox : undefined"
            allowfullscreen
            class="lp-runtime-iframe"
            @load="handleIframeLoad"
          />

          <div
            v-if="isManualValidationItem"
            class="lp-runtime-manual-validation"
          >
            <p v-if="isManualValidationDone">
              {{ t("You have indicated that you have completed this step.") }}
            </p>
            <BaseButton
              v-else
              :disabled="manualValidationSaving"
              :label="t('I have completed this step')"
              icon="account-check"
              name="manual_validation"
              type="success"
              @click="validateManualItem"
            />
          </div>
        </div>

        <div
          v-if="videoNextOverlayVisible && runtime.nextItemId && !isReportingMode"
          class="lp-runtime-video-next-overlay"
          role="dialog"
          aria-modal="true"
          :aria-label="t('Complete')"
        >
          <div class="lp-runtime-video-next-card">
            <BaseIcon
              icon="file-video"
              size="large"
            />
            <strong>{{ t("Complete") }}</strong>
            <div class="lp-runtime-video-next-actions">
              <BaseButton
                :label="t('Next')"
                icon="arrow-right"
                type="primary"
                @click="openNextItemAfterVideo"
              />
              <BaseButton
                :label="t('Close')"
                type="tertiary-alternative"
                @click="hideVideoNextOverlay"
              />
            </div>
          </div>
        </div>

        <BaseButton
          v-if="isAiLearningHelperAvailable && aiHelperMenuVisible"
          id="lp-ai-learning-helper-open"
          :label="t('AI study helper')"
          :style="aiHelperMenuStyle"
          class="lp-ai-learning-helper-trigger"
          icon="robot"
          only-icon
          type="primary"
          @click="openAiLearningHelper"
        />

        <BaseDialog
          v-model:is-visible="aiHelperDialogVisible"
          :close-label="t('Close')"
          :title="t('AI study helper')"
          class="w-[min(48rem,calc(100vw-2rem))]"
          header-icon="robot"
        >
          <div class="flex flex-col gap-4">
            <div class="rounded-lg border border-gray-25 bg-gray-15 p-3">
              <div class="mb-1 text-xs font-semibold uppercase tracking-wide text-gray-50">
                {{ t("Selected text") }}
              </div>
              <div class="max-h-32 overflow-y-auto whitespace-pre-wrap text-sm leading-6 text-gray-90">
                {{ aiHelperSelectedText }}
              </div>
            </div>

            <BaseSelect
              id="lp-ai-learning-helper-method"
              v-model="aiHelperMethod"
              :label="t('Learning technique')"
              name="lp_ai_learning_helper_method"
              :options="aiHelperMethods"
            />

            <div
              v-if="aiHelperStatus"
              class="text-sm text-gray-50"
            >
              {{ aiHelperStatus }}
            </div>

            <div
              v-if="aiHelperAnswer"
              class="rounded-lg border border-gray-25 bg-white p-4"
            >
              <div class="mb-2 text-xs font-semibold uppercase tracking-wide text-gray-50">
                {{ t("AI response") }}
              </div>
              <div
                class="lp-ai-helper-answer max-h-[min(46vh,520px)] overflow-y-auto break-words pe-1 text-sm leading-6 text-gray-90"
                v-html="renderAiMarkdown(aiHelperAnswer)"
              />
            </div>
          </div>

          <template #footer>
            <BaseButton
              id="lp-ai-learning-helper-generate"
              :is-loading="aiHelperGenerating"
              :label="t('Generate')"
              icon="magic-staff"
              type="success"
              @click="generateAiLearningHelper"
            />
          </template>
        </BaseDialog>
      </main>
    </template>
  </div>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { onBeforeRouteLeave, useRoute, useRouter } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseDialog from "../../components/basecomponents/BaseDialog.vue"
import BaseIcon from "../../components/basecomponents/BaseIcon.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import LpFinalItem from "../../components/lp/LpFinalItem.vue"
import LpImpressRuntime from "../../components/lp/LpImpressRuntime.vue"
import LpReporting from "./LpReporting.vue"
import { useNotification } from "../../composables/notification"
import { usePlatformConfig } from "../../store/platformConfig"
import { useSecurityStore } from "../../store/securityStore"
import { useCidReqStore } from "../../store/cidReq"
import { useCourseSettings } from "../../store/courseSettingStore"
import lpService from "../../services/lpService"
import permissionService from "../../services/permissionService"
import platformConfigService from "../../services/platformConfigService"
import { createScormRuntimeApi } from "../../services/scormRuntimeApi"
import { renderAiMarkdown } from "../../utils/renderAiMarkdown"
import { makeEmbeddedVideosResponsive } from "../../utils/responsiveEmbeddedVideos"
import {
  LP_EXERCISE_CONTEXT_PROVIDER,
  getLpExerciseContext,
  isInitialLpExerciseOverviewLoad,
  sameUserRoles,
} from "../../utils/lpExerciseEmbedding"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const platformConfig = usePlatformConfig()
const securityStore = useSecurityStore()
const cidReqStore = useCidReqStore()
const courseSettingsStore = useCourseSettings()
const { showErrorNotification } = useNotification()

const runtime = ref(null)
const contentFrame = ref(null)
const activeContentUrl = ref("")
const toolboxSandbox = "allow-scripts allow-forms allow-modals allow-pointer-lock"
const isLoading = ref(false)
const isChangingItem = ref(false)
const isSyncingRuntime = ref(false)
const isReturningToCStudio = ref(false)
const iframeLoading = ref(false)
const iframeReloadKey = ref(0)
const aiHelperMenuVisible = ref(false)
const aiHelperMenuPosition = ref({ left: 24, top: 24 })
const aiHelperDialogVisible = ref(false)
const aiHelperSelectedText = ref("")
const aiHelperMethod = ref("feynman")
const aiHelperAnswer = ref("")
const aiHelperStatus = ref("")
const aiHelperGenerating = ref(false)
const runtimeVideo = ref(null)
const videoNextOverlayVisible = ref(false)
const previewImageFailed = ref(false)
const errorMessage = ref("")
const menuOpen = ref(false)
const tocCollapsed = ref(false)
let mobileTocMediaQuery = null
const initialized = ref(false)
const impressActiveIsSection = ref(false)
const collapsedSections = ref(new Set())
// Item whose chapters the TOC last unfolded; 0 until the first load
let tocCurrentItemId = 0
const runtimeLoadedAt = ref(Date.now())
const clockTick = ref(Date.now())
let clockTimer = null
let refreshTimer = null
const loadedContentFrames = new WeakSet()
let trackingTimer = null
let lastBeaconAt = 0
let runtimeSyncQueue = Promise.resolve()
let pendingRuntimeSyncs = 0
let videoBookmarkElement = null
let videoBookmarkViewId = 0
let videoBookmarkLastPosition = null
let scormRuntimeContext = null
let scormRuntimeKey = ""
let toolboxCommitQueue = Promise.resolve()
let toolboxPendingCommit = null
let toolboxPendingCommitCount = 0
let restoreTeacherViewPromise = null
let youtubeApiPromise = null
let aiHelperFrameCleanup = null
let embeddedVideoCleanup = []
let embeddedVideoWatchGeneration = 0

const lpId = computed(() => Number(route.params.lpId || 0))
const hasCStudioEditorContext = computed(() => String(route.query.teachdoc || "").toLowerCase() === "edit")
const isCStudioContent = computed(() => Boolean(runtime.value?.isCStudioContent) || hasCStudioEditorContext.value)
const isToolboxContent = computed(() => Boolean(runtime.value?.isToolboxContent))
const isNativeLearningPath = computed(
  () => Number(runtime.value?.lpType) === 1 && !isCStudioContent.value && !isToolboxContent.value,
)
const isToolboxItem = computed(() => String(currentItem.value?.itemType || "").toLowerCase() === "toolbox")
const isToolboxTeacherPreview = computed(() => Boolean(runtime.value?.isToolboxPreview))
const isCStudioPreview = computed(() => {
  const previewValue = String(route.query.cstudio_preview || "").toLowerCase()

  return hasCStudioEditorContext.value && ["1", "true", "yes"].includes(previewValue)
})
const shouldRestoreTeacherView = computed(() => Boolean(runtime.value?.canEdit))
const isReportingMode = computed(() =>
  ["1", "true", "yes", "on"].includes(String(route.query.reporting || "").toLowerCase()),
)
// Opening a lesson shows it as a learner: the lesson embeds content from other
// tools, so the state has to live in the session where each of them reads it,
// not in a client-side flag. The URL only carries the intent; entering the
// runtime asks /toggle_student_view for it explicitly.
//
// Hence the default: the LP list links here without saying anything, because
// "open the lesson" always means "as a learner", and a learner is gated out of
// the toggle anyway. Only the callers that mean the opposite say so — the
// builder and the import screens pass "false" to preview as a teacher.
const wantsStudentView = computed(
  () =>
    isCStudioPreview.value ||
    ["1", "true", "yes", "on"].includes(String(route.query.isStudentView ?? "true").toLowerCase()),
)
const contextParams = computed(() => ({
  cid: Number(route.query.cid || 0),
  sid: Number(route.query.sid || 0),
  gid: Number(route.query.gid || 0),
  gradebook: Number(route.query.gradebook || 0),
  origin: String(route.query.origin || "learnpath"),
}))
const cStudioEditorUrl = computed(() => {
  if (!isCStudioPreview.value || lpId.value <= 0) {
    return ""
  }

  const query = new URLSearchParams({
    action: "redir",
    idLudiLP: String(lpId.value),
  })

  for (const key of ["cid", "sid", "gid", "gradebook"]) {
    const value = Number(contextParams.value[key] || 0)
    if (value > 0) {
      query.set(key, String(value))
    }
  }

  return `/plugin/CStudio/oel_tools_teachdoc_link.php?${query.toString()}`
})

const currentItem = computed(
  () => runtime.value?.items?.find((item) => Number(item.id) === Number(runtime.value.currentItemId)) || null,
)
const isFinalItem = computed(
  () => currentItem.value?.itemType === "final_item" && Boolean(runtime.value?.finalItem?.enabled),
)
const isManualValidationItem = computed(
  () => !isReportingMode.value && "manual_validation" === String(currentItem.value?.itemType || "").trim(),
)
const isManualValidationDone = computed(() =>
  ["completed", "passed", "succeeded"].includes(
    String(currentItem.value?.status || "")
      .trim()
      .toLowerCase(),
  ),
)
const manualValidationSaving = ref(false)
const isVideoItem = computed(
  () =>
    "video" ===
    String(currentItem.value?.itemType || "")
      .trim()
      .toLowerCase(),
)
const isAiLearningHelperAvailable = computed(
  () =>
    !isReportingMode.value &&
    !isImpressMode.value &&
    Boolean(runtime.value?.contentUrl) &&
    "document" ===
      String(currentItem.value?.itemType || "")
        .trim()
        .toLowerCase() &&
    "true" ===
      String(platformConfig.getSetting("ai_helpers.enable_ai_helpers") || "")
        .trim()
        .toLowerCase(),
)
const aiHelperMethods = computed(() => [
  { value: "mind_map", label: t("Mind mapping") },
  { value: "feynman", label: t("Feynman Technique") },
  { value: "elaborative_interrogation", label: t("Elaborative interrogation") },
  { value: "spaced_repetition", label: t("Spaced repetition") },
  { value: "sq3r", label: t("SQ3R Method") },
  { value: "analogies_metaphors", label: t("Analogies and metaphors") },
  { value: "dual_coding", label: t("Dual coding") },
  { value: "storytelling", label: t("Storytelling") },
  { value: "thematic_connections", label: t("Thematic connections") },
  { value: "interleaved_learning", label: t("Interleaved learning") },
  { value: "memory_palace", label: t("Memory palaces") },
])
const aiHelperMenuStyle = computed(() => ({
  left: `${aiHelperMenuPosition.value.left}px`,
  top: `${aiHelperMenuPosition.value.top}px`,
}))
const contentStageKey = computed(() =>
  [
    Number(runtime.value?.currentItemId || 0),
    String(currentItem.value?.itemType || ""),
    String(activeContentUrl.value || ""),
    Number(iframeReloadKey.value || 0),
  ].join(":"),
)
const previewImageUrl = computed(() => String(runtime.value?.previewImageUrl || ""))
const shouldShowPreviewImage = computed(() => {
  const url = previewImageUrl.value.trim()

  return url !== "" && !url.endsWith("/main/img/icons/128/unknown.png") && !previewImageFailed.value
})
const isImpressMode = computed(() => String(runtime.value?.displayMode || "") === "impress")
const itemsById = computed(() =>
  Object.fromEntries((runtime.value?.items || []).map((item) => [Number(item.id), item])),
)
const progressValue = computed(() => Math.min(100, Math.max(0, Number(runtime.value?.progress || 0))))
const elapsedSinceLoad = computed(() => Math.max(0, Math.floor((clockTick.value - runtimeLoadedAt.value) / 1000)))
const displayedTotalTime = computed(() => Math.max(0, Number(runtime.value?.totalTime || 0) + elapsedSinceLoad.value))
const formattedTotalTime = computed(() => formatDuration(displayedTotalTime.value))
const formattedMinimumTime = computed(() => formatDuration(Number(runtime.value?.minimumTime || 0)))
const visibleItems = computed(() => (runtime.value?.items || []).filter((item) => !hasCollapsedAncestor(item)))
const homeLabel = computed(() => {
  if (isToolboxContent.value) {
    return t("Toolbox")
  }
  if (isCStudioContent.value) {
    return t("Learning paths")
  }

  const labels = {
    0: "Course home",
    1: "Learning paths",
    2: "My courses",
    3: "Home",
    4: "My sessions",
  }

  return t(labels[Number(runtime.value?.returnLink || 0)] || "Course home")
})
const runtimeHomeUrl = computed(() =>
  buildRuntimeExitUrl(isCStudioContent.value ? runtime.value?.listUrl : runtime.value?.homeUrl),
)
const editorQuery = computed(() => ({
  ...Object.fromEntries(
    Object.entries(route.query).filter(
      ([key, value]) =>
        ["cid", "sid", "gid", "gradebook"].includes(key) && value !== undefined && value !== null && value !== "",
    ),
  ),
  isStudentView: "false",
}))
const builderRoute = computed(() => ({
  name: "LpBuilder",
  params: { node: route.params.node, lpId: route.params.lpId },
  query: editorQuery.value,
}))
const settingsRoute = computed(() => ({
  name: "LpSettings",
  params: { node: route.params.node, lpId: route.params.lpId },
  query: editorQuery.value,
}))

function handlePreviewImageError() {
  previewImageFailed.value = true
}

/**
 * Enters the student view before the runtime is fetched.
 *
 * It has to happen first: the provider resolves canManage from the session, and
 * every tool embedded inside the lesson reads the same key. Only users the
 * backend would let toggle are asked, so a learner never triggers a 403.
 * @returns {Promise<void>}
 */
async function syncRequestedStudentViewForRuntime() {
  if (!securityStore.isCourseAdmin) {
    return
  }

  try {
    const configuration = await platformConfigService.list()
    const sessionStudentViewActive = "studentview" === String(configuration?.studentview || "").toLowerCase()
    platformConfig.setStudentViewEnabled(sessionStudentViewActive)

    if (sessionStudentViewActive === wantsStudentView.value) {
      return
    }

    const nextView = await permissionService.toogleStudentView({
      cid: contextParams.value.cid,
      sid: contextParams.value.sid,
      isStudentView: wantsStudentView.value,
    })

    platformConfig.setStudentViewEnabled("studentview" === String(nextView || "").toLowerCase())
  } catch (error) {
    // The backend still decides whether Toolbox is an untracked teacher preview
    // from the authenticated user's permissions and the explicit runtime intent.
    console.error("Unable to synchronize the student view for the learning path runtime.", error)
  }
}

function restoreTeacherViewAfterRuntime() {
  if (!shouldRestoreTeacherView.value) {
    return Promise.resolve()
  }

  if (restoreTeacherViewPromise) {
    return restoreTeacherViewPromise
  }

  restoreTeacherViewPromise = (async () => {
    try {
      const configuration = await platformConfigService.list()
      const sessionView = String(configuration?.studentview || "").toLowerCase()

      if ("studentview" === sessionView) {
        // The course context is required: the backend authorizes the change through
        // the contextual roles it resolves from cid/sid, so without it a teacher who
        // is not a platform admin gets a 403 and stays stuck in the student view.
        const nextView = await permissionService.toogleStudentView({
          cid: contextParams.value.cid,
          sid: contextParams.value.sid,
          isStudentView: false,
        })

        platformConfig.setStudentViewEnabled("studentview" === String(nextView || "").toLowerCase())

        return
      }

      platformConfig.setStudentViewEnabled(false)
    } catch (error) {
      console.error("Unable to restore teacher view after leaving the learning path runtime.", error)
      platformConfig.setStudentViewEnabled(false)
    } finally {
      restoreTeacherViewPromise = null
    }
  })()

  return restoreTeacherViewPromise
}

async function openRuntimeReporting() {
  if (!runtime.value?.showReporting) {
    return
  }

  await waitForToolboxScormCommits()
  await flushVideoBookmark()
  await flushScormRuntime("runtime-reporting")
  contentFrame.value = null
  iframeLoading.value = false

  await router.replace({
    name: "LpRuntime",
    params: route.params,
    query: {
      ...route.query,
      reporting: 1,
      returnItemId: Number(runtime.value.currentItemId || route.query.item_id || 0) || undefined,
    },
  })
}

async function closeRuntimeReporting() {
  const query = { ...route.query }
  for (const key of ["reporting", "self", "returnItemId", "studentId", "groupFilter", "showTeachers"]) {
    delete query[key]
  }

  query.item_id = Number(runtime.value?.currentItemId || route.query.item_id || 0) || undefined

  await router.replace({
    name: "LpRuntime",
    params: route.params,
    query,
  })

  const data = await fetchRuntime(query.item_id || 0)
  applyRuntime(data, { contentChanged: true })
}

async function leaveRuntime(url) {
  const targetUrl = String(url || "")
  if (!targetUrl) {
    return
  }

  await waitForToolboxScormCommits()
  await flushVideoBookmark()
  await flushScormRuntime("runtime-exit")
  await restoreTeacherViewAfterRuntime()
  window.location.assign(targetUrl)
}

function buildRuntimeExitUrl(value) {
  const url = String(value || "")
  if (!url || !shouldRestoreTeacherView.value) {
    return url
  }

  try {
    const target = new URL(url, window.location.origin)
    target.searchParams.set("isStudentView", "false")
    target.searchParams.delete("temporaryStudentView")
    target.searchParams.delete("teachdoc")
    target.searchParams.delete("cstudio_preview")

    if (target.origin === window.location.origin) {
      return `${target.pathname}${target.search}${target.hash}`
    }

    return target.toString()
  } catch (error) {
    console.warn("Unable to normalize the learning path exit URL.", error)

    return url
  }
}

function formatDuration(value) {
  const seconds = Math.max(0, Number(value || 0))
  const hours = Math.floor(seconds / 3600)
  const minutes = Math.floor((seconds % 3600) / 60)
  const remainingSeconds = Math.floor(seconds % 60)

  return [hours, minutes, remainingSeconds].map((part) => String(part).padStart(2, "0")).join(":")
}

function itemLevelClass(level) {
  return `lp-runtime-level-${Math.min(Math.max(Number(level) || 0, 0), 5)}`
}

function itemIcon(itemType) {
  const icons = {
    document: "file-text",
    video: "file-video",
    readout_text: "file-text",
    final_item: "file-text",
    manual_validation: "account-check",
    quiz: "multiple-marked",
    link: "link",
    student_publication: "file-upload",
    assignments: "file-upload",
    forum: "comment",
    thread: "comment",
    survey: "form-textarea",
    sco: "file-generic",
    asset: "file-generic",
  }

  return icons[String(itemType || "")] || "file-generic"
}

function normalizedStatus(status) {
  return String(status || "")
    .trim()
    .toLowerCase()
}

function statusIcon(item) {
  if (!item.available) {
    return "lock"
  }

  const value = normalizedStatus(item.status)
  if (["completed", "passed", "succeeded", "browsed"].includes(value)) {
    return "check"
  }
  if (value === "failed") {
    return "close"
  }

  return ""
}

function statusClass(item) {
  const value = normalizedStatus(item.status)
  if (!item.available) {
    return "lp-runtime-status lp-runtime-status--locked"
  }
  if (["completed", "passed", "succeeded", "browsed"].includes(value)) {
    return "lp-runtime-status lp-runtime-status--completed"
  }
  if (value === "failed") {
    return "lp-runtime-status lp-runtime-status--failed"
  }

  return "lp-runtime-status"
}

function sectionExpanded(itemId) {
  return !collapsedSections.value.has(Number(itemId))
}

function toggleSection(itemId) {
  if (!runtime.value?.accordionToc) {
    return
  }

  const next = new Set(collapsedSections.value)
  const id = Number(itemId)
  if (next.has(id)) {
    next.delete(id)
  } else {
    next.add(id)
  }
  collapsedSections.value = next
}

function hasCollapsedAncestor(item) {
  let parentId = Number(item.parentId || 0)
  const visited = new Set()
  while (parentId > 0 && !visited.has(parentId)) {
    if (collapsedSections.value.has(parentId)) {
      return true
    }
    visited.add(parentId)
    parentId = Number(itemsById.value[parentId]?.parentId || 0)
  }

  return false
}

function expandCurrentAncestors() {
  if (!runtime.value?.currentItemId) {
    return
  }

  const next = new Set(collapsedSections.value)
  let parentId = Number(itemsById.value[Number(runtime.value.currentItemId)]?.parentId || 0)
  const visited = new Set()
  while (parentId > 0 && !visited.has(parentId)) {
    next.delete(parentId)
    visited.add(parentId)
    parentId = Number(itemsById.value[parentId]?.parentId || 0)
  }
  collapsedSections.value = next
}

function collapseTocOnMobile() {
  if (isNativeLearningPath.value && !isImpressMode.value && mobileTocMediaQuery?.matches) {
    tocCollapsed.value = true
  }
}

function toggleToc() {
  tocCollapsed.value = !tocCollapsed.value
}

function clearScormRuntime() {
  if (window.API === scormRuntimeContext?.api12) {
    delete window.API
  }
  if (window.api === scormRuntimeContext?.api12) {
    delete window.api
  }
  if (window.API_1484_11 === scormRuntimeContext?.api2004) {
    delete window.API_1484_11
  }
  if (window.api_1484_11 === scormRuntimeContext?.api2004) {
    delete window.api_1484_11
  }

  scormRuntimeContext?.destroy()
  scormRuntimeContext = null
  scormRuntimeKey = ""
}

async function flushScormRuntime(reason = "flush") {
  if (!scormRuntimeContext) {
    return
  }

  await scormRuntimeContext.flush(reason)
}

function queueToolboxScormCommit(itemId, payload) {
  const queuedPayload = {
    ...payload,
    values: { ...(payload?.values || {}) },
    changedKeys: [...(payload?.changedKeys || [])],
  }

  toolboxPendingCommit = {
    itemId,
    payload: queuedPayload,
  }
  toolboxPendingCommitCount += 1

  const persist = async () => {
    let persisted = false

    try {
      await lpService.commitScormRuntime(lpId.value, itemId, contextParams.value, queuedPayload)
      persisted = true
    } catch (error) {
      console.warn("Unable to persist Toolbox SCORM progress.", error)
      throw error
    } finally {
      toolboxPendingCommitCount = Math.max(0, toolboxPendingCommitCount - 1)
      if (toolboxPendingCommitCount === 0 && persisted) {
        toolboxPendingCommit = null
      }
    }
  }

  toolboxCommitQueue = toolboxCommitQueue.then(persist, persist)

  return toolboxCommitQueue
}

async function waitForToolboxScormCommits() {
  while (toolboxPendingCommitCount > 0) {
    const queue = toolboxCommitQueue
    try {
      await queue
    } catch {
      // The commit failure is already logged by queueToolboxScormCommit().
    }

    if (queue === toolboxCommitQueue && toolboxPendingCommitCount === 0) {
      break
    }
  }
}

function flushPendingToolboxCommitBeacon(reason = "pagehide") {
  if (!toolboxPendingCommit) {
    return
  }

  const { itemId, payload } = toolboxPendingCommit
  const values = { ...(payload.values || {}) }
  const sessionTimeKey = payload.version === "2004" ? "cmi.session_time" : "cmi.core.session_time"
  delete values[sessionTimeKey]

  lpService.commitScormRuntimeBeacon(lpId.value, itemId, contextParams.value, {
    ...payload,
    values,
    changedKeys: (payload.changedKeys || []).filter((key) => key !== sessionTimeKey),
    reason,
  })
}

function handleScormNavigate(navRequest, data) {
  const request = String(navRequest || "").trim()

  if (request === "continue" && data?.nextItemId) {
    void openItem(data.nextItemId)
    return
  }
  if (request === "previous" && data?.previousItemId) {
    void openItem(data.previousItemId)
    return
  }
  if (["exit", "exitAll", "suspendAll", "abandon", "abandonAll"].includes(request)) {
    void leaveRuntime(runtimeHomeUrl.value)
  }
}

function installScormRuntime(data, { forceRecreate = false } = {}) {
  const config = data?.scorm || {}
  const itemId = Number(data?.currentItemId || 0)
  const itemViewId = Number(config.itemViewId || 0)
  const version = String(config.version || "")
  const itemType = String(config.itemType || "").toLowerCase()
  const toolboxBridgeOwnsRuntime = Boolean(data?.isToolboxContent) || itemType === "toolbox"
  const key = config.enabled && itemId > 0 && itemViewId > 0 ? `${lpId.value}:${itemId}:${itemViewId}:${version}` : ""

  if (!key || toolboxBridgeOwnsRuntime) {
    clearScormRuntime()
    return
  }
  if (key === scormRuntimeKey && scormRuntimeContext && !forceRecreate) {
    return
  }

  clearScormRuntime()

  scormRuntimeContext = createScormRuntimeApi({
    version,
    initialValues: config.values || {},
    forceCommit: Boolean(config.forceCommit),
    debug: Boolean(config.debug),
    lpId: lpId.value,
    itemId,
    itemViewId,
    lpViewId: Number(config.lpViewId || 0),
    userId: Number(config.userId || 0),
    lpType: Number(config.lpType || 0),
    itemType: String(config.itemType || ""),
    hasNextItem: Boolean(data?.nextItemId),
    hasPreviousItem: Boolean(data?.previousItemId),
    commit: async (payload) => {
      await lpService.commitScormRuntime(lpId.value, itemId, contextParams.value, {
        ...payload,
        itemId,
        itemViewId,
        version,
      })
    },
    beacon: (payload) =>
      lpService.commitScormRuntimeBeacon(lpId.value, itemId, contextParams.value, {
        ...payload,
        itemId,
        itemViewId,
        version,
      }),
    onCommitted: scheduleRuntimeRefresh,
    onNavigate: (navRequest) => handleScormNavigate(navRequest, data),
  })
  scormRuntimeKey = key

  if (version === "2004") {
    window.API_1484_11 = scormRuntimeContext.api2004
    window.api_1484_11 = scormRuntimeContext.api2004
    delete window.API
    delete window.api
  } else {
    window.API = scormRuntimeContext.api12
    window.api = scormRuntimeContext.api12
    delete window.API_1484_11
    delete window.api_1484_11
  }
}

async function returnToCStudio() {
  if (isReturningToCStudio.value || !cStudioEditorUrl.value) {
    return
  }

  isReturningToCStudio.value = true
  await waitForToolboxScormCommits()
  await flushScormRuntime("cstudio-return")
  await restoreTeacherViewAfterRuntime()
  window.location.assign(cStudioEditorUrl.value)
}

function stopCurrentVideoPlayback() {
  const video = videoBookmarkElement || runtimeVideo.value
  if (!(video instanceof HTMLVideoElement)) {
    return
  }

  try {
    video.pause()
  } catch (error) {
    console.warn("Unable to stop the current LP video before changing item.", error)
  }
}

function clearVideoBookmark() {
  videoBookmarkElement = null
  videoBookmarkViewId = 0
  videoBookmarkLastPosition = null
}

function prepareVideoBookmark(video) {
  if (!(video instanceof HTMLVideoElement) || video.readyState < 1) {
    return
  }

  const viewId = Number(runtime.value?.videoResumeItemViewId || 0)
  if (videoBookmarkElement === video && videoBookmarkViewId === viewId) {
    return
  }

  videoBookmarkElement = video
  videoBookmarkViewId = viewId
  const position = Number(runtime.value?.videoResumePosition || 0)
  videoBookmarkLastPosition = position
  if (viewId > 0 && Number.isFinite(video.duration) && position > 0 && position < video.duration) {
    video.currentTime = position
  }
}

function buildRuntimeSyncPayload() {
  const payload = { itemId: Number(runtime.value?.currentItemId || 0) }
  const video = videoBookmarkElement
  if (
    videoBookmarkViewId > 0 &&
    videoBookmarkViewId === Number(runtime.value?.videoResumeItemViewId || 0) &&
    video instanceof HTMLVideoElement &&
    video.readyState >= 1 &&
    Number.isFinite(video.duration) &&
    Number.isFinite(video.currentTime)
  ) {
    payload.videoResumeItemViewId = videoBookmarkViewId
    payload.videoResumePosition = video.ended ? 0 : Math.max(0, Math.min(604800, Math.floor(video.currentTime)))
  }
  return payload
}

// Serialize the existing sync requests so a pause/seek or navigation cannot overtake a timer sync.
function enqueueRuntimeSync(payload) {
  const id = lpId.value
  const params = { ...contextParams.value }
  if (payload.videoResumeItemViewId) {
    videoBookmarkLastPosition = payload.videoResumePosition
  }
  pendingRuntimeSyncs += 1
  isSyncingRuntime.value = true
  runtimeSyncQueue = runtimeSyncQueue.then(async () => {
    try {
      await lpService.syncRuntime(id, params, payload)
    } catch (error) {
      if (
        payload.videoResumeItemViewId === videoBookmarkViewId &&
        payload.videoResumePosition === videoBookmarkLastPosition
      ) {
        videoBookmarkLastPosition = null
      }
      console.error("[LearningPathRuntime] Unable to synchronize runtime progress.", error)
    } finally {
      pendingRuntimeSyncs -= 1
      isSyncingRuntime.value = pendingRuntimeSyncs > 0
    }
  })
  return runtimeSyncQueue
}

function flushVideoBookmark() {
  const payload = buildRuntimeSyncPayload()
  if (!payload.videoResumeItemViewId || payload.videoResumePosition === videoBookmarkLastPosition) {
    return runtimeSyncQueue
  }
  return enqueueRuntimeSync(payload)
}

function handleVideoBookmarkChange(event) {
  if (event?.target !== videoBookmarkElement || isChangingItem.value || isLoading.value || isReportingMode.value) {
    return
  }
  void flushVideoBookmark()
}

function hideVideoNextOverlay() {
  videoNextOverlayVisible.value = false
}

function showVideoNextOverlay() {
  if (Number(runtime.value?.nextItemId || 0) > 0) {
    videoNextOverlayVisible.value = true
  }
}

async function leaveVideoFullscreen() {
  if (document.fullscreenElement && typeof document.exitFullscreen === "function") {
    await document.exitFullscreen().catch(() => {})
  }
}

async function handleVideoEnded(event) {
  handleVideoBookmarkChange(event)
  await leaveVideoFullscreen()
  showVideoNextOverlay()
}

function openNextItemAfterVideo() {
  const nextItemId = Number(runtime.value?.nextItemId || 0)
  hideVideoNextOverlay()
  if (nextItemId > 0) {
    void openItem(nextItemId)
  }
}

function clearEmbeddedVideoWatchers() {
  embeddedVideoWatchGeneration += 1
  while (embeddedVideoCleanup.length) {
    const cleanup = embeddedVideoCleanup.pop()
    try {
      cleanup?.()
    } catch (error) {
      console.warn("Unable to clean up the embedded LP video watcher.", error)
    }
  }
}

function loadYoutubeIframeApi() {
  if (window.YT?.Player) {
    return Promise.resolve(window.YT)
  }
  if (youtubeApiPromise) {
    return youtubeApiPromise
  }

  youtubeApiPromise = new Promise((resolve, reject) => {
    const previousReady = window.onYouTubeIframeAPIReady
    window.onYouTubeIframeAPIReady = () => {
      if (typeof previousReady === "function") {
        previousReady()
      }
      resolve(window.YT)
    }

    const existingScript = document.querySelector('script[src="https://www.youtube.com/iframe_api"]')
    if (!existingScript) {
      const script = document.createElement("script")
      script.src = "https://www.youtube.com/iframe_api"
      script.async = true
      script.onerror = () => reject(new Error("Unable to load the YouTube iframe API."))
      document.head.appendChild(script)
    }
  }).catch((error) => {
    youtubeApiPromise = null
    throw error
  })

  return youtubeApiPromise
}

async function setupEmbeddedVideoWatchers(frame) {
  clearEmbeddedVideoWatchers()
  hideVideoNextOverlay()
  if (
    "link" !==
    String(currentItem.value?.itemType || "")
      .trim()
      .toLowerCase()
  ) {
    return
  }
  const generation = embeddedVideoWatchGeneration

  let frameDocument
  try {
    frameDocument = frame?.contentDocument || frame?.contentWindow?.document
  } catch {
    return
  }
  if (!frameDocument) {
    return
  }

  const youtubeFrames = Array.from(
    frameDocument.querySelectorAll(
      "iframe.youtube-player, iframe[src*='youtube.com/embed/'], iframe[src*='youtube-nocookie.com/embed/']",
    ),
  )
  if (!youtubeFrames.length) {
    return
  }

  for (const youtubeFrame of youtubeFrames) {
    try {
      const url = new URL(youtubeFrame.src, window.location.href)
      url.searchParams.set("enablejsapi", "1")
      url.searchParams.set("origin", window.location.origin)
      youtubeFrame.src = url.toString()
    } catch (error) {
      console.warn("Unable to normalize the embedded YouTube URL.", error)
    }
  }

  try {
    const YT = await loadYoutubeIframeApi()
    if (generation !== embeddedVideoWatchGeneration || contentFrame.value !== frame) {
      return
    }

    for (const youtubeFrame of youtubeFrames) {
      const player = new YT.Player(youtubeFrame, {
        events: {
          onStateChange(event) {
            if (event.data === YT.PlayerState.ENDED) {
              void handleVideoEnded()
            } else if (event.data === YT.PlayerState.PLAYING) {
              hideVideoNextOverlay()
            }
          },
        },
      })
      embeddedVideoCleanup.push(() => player?.destroy?.())
    }
  } catch (error) {
    console.warn("Unable to watch the embedded YouTube player.", error)
  }
}

function clearAiLearningHelperFrameBinding() {
  if (typeof aiHelperFrameCleanup === "function") {
    aiHelperFrameCleanup()
  }

  aiHelperFrameCleanup = null
  aiHelperMenuVisible.value = false
}

function resetAiLearningHelper() {
  clearAiLearningHelperFrameBinding()
  aiHelperDialogVisible.value = false
  aiHelperSelectedText.value = ""
  aiHelperAnswer.value = ""
  aiHelperStatus.value = ""
  aiHelperGenerating.value = false
}

function getAiLearningHelperFrameDocument() {
  const frame = contentFrame.value
  if (!frame) {
    return null
  }

  try {
    return frame.contentDocument || frame.contentWindow?.document || null
  } catch (error) {
    console.warn("[LearningPathRuntime] Unable to access the document iframe for the AI study helper.", error)
    return null
  }
}

function readAiLearningHelperSelection(frameDocument = getAiLearningHelperFrameDocument()) {
  if (!frameDocument) {
    return ""
  }

  try {
    return String(frameDocument.getSelection?.()?.toString() || "").trim()
  } catch {
    return ""
  }
}

function updateAiLearningHelperMenu(event, frameDocument) {
  if (!isAiLearningHelperAvailable.value) {
    aiHelperMenuVisible.value = false
    return
  }

  const selectedText = readAiLearningHelperSelection(frameDocument)
  if (!selectedText) {
    aiHelperMenuVisible.value = false
    return
  }

  aiHelperSelectedText.value = selectedText.substring(0, 5000)

  let left = Number(event?.clientX || 24) + 12
  let top = Number(event?.clientY || 24) + 12

  try {
    const frame = contentFrame.value
    if (frame && frameDocument === getAiLearningHelperFrameDocument()) {
      const rect = frame.getBoundingClientRect()
      left += rect.left
      top += rect.top
    }
  } catch (error) {
    console.warn("[LearningPathRuntime] Unable to position the AI study helper beside the selection.", error)
  }

  aiHelperMenuPosition.value = {
    left: Math.max(12, Math.min(left, window.innerWidth - 64)),
    top: Math.max(12, Math.min(top, window.innerHeight - 64)),
  }
  aiHelperMenuVisible.value = true
}

function bindAiLearningHelperFrame() {
  clearAiLearningHelperFrameBinding()

  if (!isAiLearningHelperAvailable.value) {
    return
  }

  const frameDocument = getAiLearningHelperFrameDocument()
  if (!frameDocument) {
    return
  }

  const handleMouseUp = (event) => {
    window.setTimeout(() => updateAiLearningHelperMenu(event, frameDocument), 10)
  }
  const handleKeyUp = () => {
    window.setTimeout(() => {
      if (readAiLearningHelperSelection(frameDocument)) {
        updateAiLearningHelperMenu({ clientX: 24, clientY: 24 }, frameDocument)
      } else {
        aiHelperMenuVisible.value = false
      }
    }, 10)
  }
  const handleContextMenu = (event) => {
    if (!readAiLearningHelperSelection(frameDocument)) {
      return
    }

    event.preventDefault()
    updateAiLearningHelperMenu(event, frameDocument)
  }

  frameDocument.addEventListener("mouseup", handleMouseUp)
  frameDocument.addEventListener("keyup", handleKeyUp)
  frameDocument.addEventListener("contextmenu", handleContextMenu)

  aiHelperFrameCleanup = () => {
    frameDocument.removeEventListener("mouseup", handleMouseUp)
    frameDocument.removeEventListener("keyup", handleKeyUp)
    frameDocument.removeEventListener("contextmenu", handleContextMenu)
  }
}

function openAiLearningHelper() {
  if (!isAiLearningHelperAvailable.value || !aiHelperSelectedText.value) {
    return
  }

  aiHelperMenuVisible.value = false
  aiHelperAnswer.value = ""
  aiHelperStatus.value = ""
  aiHelperDialogVisible.value = true
}

function getAiLearningHelperLanguage() {
  // Mirrors the course_lang resolution in useLocale() / LocaleSubscriber::
  // getCurrentLanguage(): the course language is authoritative, except when
  // the course opts into "show_course_in_user_language", in which case the
  // user's own locale takes over.
  const course = cidReqStore.course
  if (course) {
    const userLocale = String(securityStore.user?.locale || "").trim()
    if ("1" === courseSettingsStore.getSetting("show_course_in_user_language") && userLocale) {
      return userLocale
    }

    const courseLanguage = String(course.courseLanguage || "").trim()
    if (courseLanguage) {
      return courseLanguage
    }
  }

  const platformLanguage = String(platformConfig.getSetting("language.platform_language") || "").trim()

  return platformLanguage || "en"
}

async function generateAiLearningHelper() {
  const currentItemId = Number(runtime.value?.currentItemId || 0)
  if (
    !isAiLearningHelperAvailable.value ||
    currentItemId <= 0 ||
    !aiHelperSelectedText.value ||
    aiHelperGenerating.value
  ) {
    return
  }

  aiHelperGenerating.value = true
  aiHelperAnswer.value = ""
  aiHelperStatus.value = t("Generating...")

  try {
    const result = await lpService.generateAiLearningHelper(
      {
        ...contextParams.value,
        origin: "learnpath",
        lp_id: lpId.value,
        lp_item_id: currentItemId,
      },
      {
        cid: contextParams.value.cid,
        sid: contextParams.value.sid,
        lp_id: lpId.value,
        lp_item_id: currentItemId,
        selected_text: aiHelperSelectedText.value,
        method: aiHelperMethod.value,
        language: getAiLearningHelperLanguage(),
      },
    )

    if (!result?.success) {
      throw new Error(result?.text || t("AI request failed."))
    }

    aiHelperAnswer.value = String(result.text || "")
    aiHelperStatus.value = ""
  } catch (error) {
    aiHelperStatus.value =
      error?.response?.data?.text ||
      error?.response?.data?.["hydra:description"] ||
      error?.message ||
      t("AI request failed.")
  } finally {
    aiHelperGenerating.value = false
  }
}

function applyRuntime(data, { contentChanged = false } = {}) {
  if (!data.runtimeSupported && data.legacyFallbackUrl) {
    window.location.replace(data.legacyFallbackUrl)
    return false
  }

  if (contentChanged) {
    stopCurrentVideoPlayback()
    clearVideoBookmark()
    hideVideoNextOverlay()
    clearEmbeddedVideoWatchers()
    resetAiLearningHelper()
    contentFrame.value = null
  }

  installScormRuntime(data, { forceRecreate: contentChanged })
  runtime.value = data
  if (!contentChanged && videoBookmarkElement) {
    prepareVideoBookmark(videoBookmarkElement)
  }
  if (contentChanged) {
    activeContentUrl.value = String(data?.contentUrl || "")
  }
  previewImageFailed.value = false
  runtimeLoadedAt.value = Date.now()
  clockTick.value = Date.now()

  if (!initialized.value) {
    menuOpen.value = Boolean(data.showToolbarByDefault)
    tocCollapsed.value = String(data.displayMode || "") === "embedframe"
    collapseTocOnMobile()
    // lp.lp_view_accordion: every chapter starts folded, the learner unfolds the ones they need
    if (data.accordionToc) {
      collapsedSections.value = new Set(
        (data.items || []).filter((item) => item.isSection && item.hasChildren).map((item) => Number(item.id)),
      )
    }
    initialized.value = true
  }

  if (contentChanged) {
    if (data.contentUrl) {
      iframeReloadKey.value += 1
    }
    iframeLoading.value = Boolean(data.contentUrl) && !data.externalLinkRequiresNewTab
  }

  // Unfold the chapters of the item only when the learner moves to another one: not on the first
  // load, which keeps every chapter folded, nor on a state refresh, which would reopen a chapter the
  // learner just folded.
  const currentItemId = Number(data.currentItemId || 0)
  if (currentItemId !== tocCurrentItemId) {
    if (tocCurrentItemId > 0) {
      nextTick(expandCurrentAncestors)
    }
    tocCurrentItemId = currentItemId
  }

  return true
}

async function fetchRuntime(itemId = 0) {
  return await lpService.getRuntime(lpId.value, {
    ...contextParams.value,
    isStudentView: wantsStudentView.value ? "true" : "false",
    itemId: Number(itemId || 0) > 0 ? Number(itemId) : undefined,
  })
}

async function syncRuntimeState() {
  if (
    !runtime.value ||
    isToolboxTeacherPreview.value ||
    isReportingMode.value ||
    isChangingItem.value ||
    isSyncingRuntime.value ||
    impressActiveIsSection.value ||
    !runtime.value.currentItemId
  ) {
    return
  }

  await enqueueRuntimeSync(buildRuntimeSyncPayload())
}

async function refreshRuntimeState() {
  if (!runtime.value || isChangingItem.value) {
    return
  }

  try {
    await syncRuntimeState()
    const data = await fetchRuntime(runtime.value.currentItemId)
    applyRuntime(data)
  } catch (error) {
    console.error("[LearningPathRuntime] Unable to refresh runtime state.", error)
  }
}

function scheduleRuntimeRefresh() {
  window.clearTimeout(refreshTimer)
  refreshTimer = window.setTimeout(refreshRuntimeState, 300)
}

async function loadRuntime({ recordCurrent = true } = {}) {
  if (!lpId.value || !contextParams.value.cid) {
    errorMessage.value = t("An error occurred")
    return
  }

  isLoading.value = true
  errorMessage.value = ""

  try {
    const itemId = Number(route.query.item_id || 0)
    const data = await fetchRuntime(itemId)

    const toolboxTeacherPreview = Boolean(data.isToolboxContent && data.canManage)
    const recordItem = recordCurrent && !toolboxTeacherPreview && data.runtimeSupported && data.currentItemId > 0
    // Opening the item may create a new LP item view and therefore change the
    // exercise URL. Do not boot a second SPA with the provisional view id.
    const deferExercise =
      recordItem && getLpExerciseContext(data.contentUrl, window.location.origin)?.page === "overview"

    if (!deferExercise && !applyRuntime(data, { contentChanged: true })) {
      return
    }

    if (recordItem) {
      await lpService.openRuntimeItem(lpId.value, contextParams.value, {
        itemId: data.currentItemId,
        allowNewAttempt: false,
      })
      const refreshedData = await fetchRuntime(data.currentItemId)
      const contentChanged =
        deferExercise ||
        Number(refreshedData.currentItemId || 0) !== Number(data.currentItemId || 0) ||
        String(refreshedData.contentUrl || "") !== String(data.contentUrl || "")

      applyRuntime(refreshedData, { contentChanged })
    }
  } catch (error) {
    errorMessage.value = error?.response?.data?.["hydra:description"] || t("Loading failed.")
    showErrorNotification(error)
  } finally {
    isLoading.value = false
  }
}

async function validateManualItem() {
  const itemId = Number(currentItem.value?.id || 0)
  if (!itemId || manualValidationSaving.value) {
    return
  }

  manualValidationSaving.value = true
  try {
    await lpService.validateRuntimeManualItem(lpId.value, contextParams.value, itemId)
    applyRuntime(await fetchRuntime(itemId), { contentChanged: false })
  } catch (error) {
    showErrorNotification(error)
  } finally {
    manualValidationSaving.value = false
  }
}

async function openItem(itemId) {
  const id = Number(itemId || 0)
  if (!id || isChangingItem.value || !runtime.value) {
    return
  }

  impressActiveIsSection.value = false
  isChangingItem.value = true
  stopCurrentVideoPlayback()
  hideVideoNextOverlay()
  clearEmbeddedVideoWatchers()
  resetAiLearningHelper()
  iframeLoading.value = true

  try {
    await flushVideoBookmark()
    await waitForToolboxScormCommits()
    await flushScormRuntime("navigation")
    contentFrame.value = null
    await lpService.openRuntimeItem(lpId.value, contextParams.value, {
      itemId: id,
      allowNewAttempt: true,
    })
    const query = { ...route.query, item_id: id }
    for (const key of ["reporting", "self", "returnItemId", "studentId", "groupFilter", "showTeachers"]) {
      delete query[key]
    }

    await router.replace({
      name: "LpRuntime",
      params: route.params,
      query,
    })
    const data = await fetchRuntime(id)
    applyRuntime(data, { contentChanged: true })
    collapseTocOnMobile()
  } catch (error) {
    iframeLoading.value = false
    showErrorNotification(error)
  } finally {
    isChangingItem.value = false
  }
}

function handleIframeLoad(event) {
  contentFrame.value = event?.target || contentFrame.value
  iframeLoading.value = false
  if (
    isNativeLearningPath.value &&
    !isImpressMode.value &&
    !runtime.value?.scorm?.enabled &&
    ["document", "readout_text"].includes(
      String(currentItem.value?.itemType || "")
        .trim()
        .toLowerCase(),
    )
  ) {
    makeEmbeddedVideosResponsive(contentFrame.value)
  }
  void setupEmbeddedVideoWatchers(contentFrame.value)
  bindAiLearningHelperFrame()
  scormRuntimeContext?.logLms("Content iframe load event starts", 2)
  scormRuntimeContext?.logLms("Content type is SCO; skipping auto LMSInitialize()", 2)
  // The native overview is read-only, and the parent has just fetched the
  // recorded item state. Later loads, completion messages, focus, visibility
  // changes and the tracking timer still refresh progress as before.
  if (
    isImpressMode.value ||
    !isInitialLpExerciseOverviewLoad(
      contentFrame.value,
      activeContentUrl.value,
      window.location.origin,
      loadedContentFrames,
    )
  ) {
    scheduleRuntimeRefresh()
  }
}

function handleMediaLoad(event) {
  prepareVideoBookmark(event?.target)
  clearEmbeddedVideoWatchers()
  resetAiLearningHelper()
  contentFrame.value = null
  iframeLoading.value = false
  scheduleRuntimeRefresh()
}

function handleImpressActiveChange(item) {
  const isSection = Boolean(item?.isSection)
  if (isSection && !impressActiveIsSection.value) {
    stopCurrentVideoPlayback()
    void flushVideoBookmark()
    clearVideoBookmark()
    void flushScormRuntime("presentation-section")
    void syncRuntimeState()
  }

  impressActiveIsSection.value = isSection
  if (isSection) {
    hideVideoNextOverlay()
    clearEmbeddedVideoWatchers()
    resetAiLearningHelper()
    contentFrame.value = null
    iframeLoading.value = false
  }
}

async function handleRuntimeMessage(event) {
  if (event.source !== contentFrame.value?.contentWindow) {
    return
  }

  const data = event?.data
  if ((isToolboxContent.value || isToolboxItem.value) && data?.type === "chamilo-toolbox-scorm-commit") {
    const values = data?.values
    const changedKeys = data?.changedKeys
    const config = runtime.value?.scorm || {}
    const itemId = Number(runtime.value?.currentItemId || 0)
    const itemViewId = Number(config.itemViewId || 0)
    const version = String(config.version || "")

    if (
      isToolboxTeacherPreview.value ||
      !values ||
      typeof values !== "object" ||
      Array.isArray(values) ||
      !Array.isArray(changedKeys) ||
      !changedKeys.every((key) => typeof key === "string") ||
      itemId <= 0 ||
      itemViewId <= 0 ||
      !version
    ) {
      scheduleRuntimeRefresh()
      return
    }

    const payload = {
      values,
      changedKeys,
      terminated: Boolean(data?.terminated),
      reason: String(data?.reason || "commit").substring(0, 64),
      itemId,
      itemViewId,
      version,
    }

    if (payload.reason === "pagehide") {
      lpService.commitScormRuntimeBeacon(lpId.value, itemId, contextParams.value, payload)
      return
    }

    try {
      await queueToolboxScormCommit(itemId, payload)
    } catch {
      // The commit failure is already logged by queueToolboxScormCommit().
    }

    scheduleRuntimeRefresh()
    return
  }

  if (!runtime.value?.isToolboxContent) {
    scheduleRuntimeRefresh()
  }
}

function handleVisibilityChange() {
  if (document.hidden) {
    handlePageHide()
    return
  }

  scheduleRuntimeRefresh()
}

function handlePageHide() {
  const now = Date.now()
  flushPendingToolboxCommitBeacon("pagehide")
  scormRuntimeContext?.flushBeacon("pagehide")
  const payload = buildRuntimeSyncPayload()
  if (
    isToolboxTeacherPreview.value ||
    isChangingItem.value ||
    isReportingMode.value ||
    isSyncingRuntime.value ||
    now - lastBeaconAt < 1000 ||
    !runtime.value ||
    !runtime.value.currentItemId
  ) {
    return
  }

  lastBeaconAt = now
  lpService.syncRuntimeBeacon(lpId.value, contextParams.value, payload)
}

onBeforeRouteLeave(async (to) => {
  await flushVideoBookmark()
  await waitForToolboxScormCommits()
  await flushScormRuntime("route-leave")

  if ("LpRuntime" !== to.name) {
    await restoreTeacherViewAfterRuntime()
  }
})

function provideLpExerciseContext(source, url, childUser) {
  const frame = contentFrame.value
  const expected = getLpExerciseContext(activeContentUrl.value, window.location.origin)
  const requested = getLpExerciseContext(url, window.location.origin)
  const { cid, sid, gid } = contextParams.value

  if (
    !frame ||
    frame.contentWindow !== source ||
    !expected ||
    expected.page !== "overview" ||
    expected.itemViewId <= 0 ||
    !requested ||
    requested.href !== expected.href ||
    frame.src !== expected.href ||
    expected.cid !== cid ||
    expected.sid !== sid ||
    expected.gid !== gid ||
    gid !== 0 ||
    expected.lpId !== lpId.value ||
    expected.itemId !== Number(runtime.value?.currentItemId) ||
    isImpressMode.value ||
    isToolboxContent.value ||
    isCStudioContent.value ||
    !securityStore.isAuthenticated ||
    securityStore.sessionLost ||
    securityStore.isLoading ||
    securityStore.isCourseAdmin ||
    !sameUserRoles(securityStore.user, childUser)
  ) {
    return null
  }

  return cidReqStore.getLoadedLpExerciseContext(cid, sid)
}

onMounted(() => {
  mobileTocMediaQuery = window.matchMedia("(max-width: 767px)")
  mobileTocMediaQuery.addEventListener("change", collapseTocOnMobile)
  window[LP_EXERCISE_CONTEXT_PROVIDER] = provideLpExerciseContext
  document.documentElement.classList.add("lp-runtime-document")
  document.body.classList.add("lp-runtime-document")
  window.addEventListener("message", handleRuntimeMessage)
  window.addEventListener("focus", scheduleRuntimeRefresh)
  window.addEventListener("pagehide", handlePageHide)
  document.addEventListener("visibilitychange", handleVisibilityChange)
  clockTimer = window.setInterval(() => {
    clockTick.value = Date.now()
  }, 1000)
  trackingTimer = window.setInterval(() => {
    void syncRuntimeState()
  }, 30000)
  void syncRequestedStudentViewForRuntime().then(loadRuntime)
})

onBeforeUnmount(() => {
  mobileTocMediaQuery?.removeEventListener("change", collapseTocOnMobile)
  mobileTocMediaQuery = null
  if (window[LP_EXERCISE_CONTEXT_PROVIDER] === provideLpExerciseContext) {
    delete window[LP_EXERCISE_CONTEXT_PROVIDER]
  }
  document.documentElement.classList.remove("lp-runtime-document")
  document.body.classList.remove("lp-runtime-document")
  window.removeEventListener("message", handleRuntimeMessage)
  window.removeEventListener("focus", scheduleRuntimeRefresh)
  window.removeEventListener("pagehide", handlePageHide)
  document.removeEventListener("visibilitychange", handleVisibilityChange)
  window.clearInterval(clockTimer)
  window.clearInterval(trackingTimer)
  window.clearTimeout(refreshTimer)
  flushPendingToolboxCommitBeacon("unmount")
  scormRuntimeContext?.flushBeacon("unmount")
  stopCurrentVideoPlayback()
  clearVideoBookmark()
  clearEmbeddedVideoWatchers()
  resetAiLearningHelper()
  clearScormRuntime()
})
</script>

<style>
html.lp-runtime-document,
body.lp-runtime-document {
  width: 100%;
  height: 100%;
  margin: 0;
  overflow: hidden;
}
</style>

<style scoped>
.lp-ai-helper-answer :deep(ul) {
  list-style-type: disc;
  padding-inline-start: 1.5rem;
}

.lp-ai-helper-answer :deep(ol) {
  list-style-type: decimal;
  padding-inline-start: 1.5rem;
}

.lp-ai-helper-answer :deep(hr) {
  margin-block: 0.75rem;
}

.lp-ai-helper-answer :deep(a) {
  text-decoration: underline;
}

.lp-toolbox-preview-notice {
  z-index: 30;
  display: flex;
  width: fit-content;
  max-width: calc(100% - 6rem);
  flex: 0 0 auto;
  align-items: center;
  gap: 0.5rem;
  margin-bottom: 0.625rem;
  border: 1px solid rgb(var(--color-primary-base) / 0.22);
  border-radius: 0.5rem;
  background: rgb(var(--color-primary-base) / 0.06);
  padding: 0.4375rem 0.625rem;
  color: #475467;
  font-size: 0.8125rem;
  line-height: 1.25rem;
}

.lp-toolbox-preview-notice div {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 0.25rem;
}

.lp-toolbox-preview-notice strong {
  color: #344054;
}

.lp-runtime-content--toolbox-preview {
  display: flex;
  flex-direction: column;
}

.lp-runtime-content--toolbox-preview .lp-runtime-content-stage {
  height: auto;
  flex: 1 1 auto;
  min-height: 0;
}

#cstudio-preview-back-button {
  position: fixed;
  top: 14px;
  inset-inline-end: 20px;
  z-index: 2147483000;
  border: 1px solid #d1d5db;
  border-radius: 999px;
  background: #ffffff;
  box-shadow: 0 4px 14px rgb(0 0 0 / 16%);
  color: #111827 !important;
}

#cstudio-preview-loading {
  position: fixed;
  inset: 0;
  z-index: 2147482999;
  display: flex;
  align-items: center;
  justify-content: center;
  background: rgb(255 255 255 / 72%);
}

#cstudio-preview-loading span {
  padding: 14px 18px;
  border: 1px solid #d1d5db;
  border-radius: 14px;
  background: #ffffff;
  box-shadow: 0 5px 18px rgb(0 0 0 / 14%);
  font-weight: 600;
}

.lp-runtime-player {
  --lp-sidebar-width: 300px;
  --lp-sidebar-collapsed-width: 64px;
  position: fixed;
  inset: 0;
  z-index: 100;
  display: flex;
  width: 100vw;
  height: 100vh;
  overflow: hidden;
  background: #ffffff;
  color: #333333;
}

.lp-runtime-screen-state {
  display: grid;
  width: 100%;
  height: 100%;
  place-content: center;
  background: #ffffff;
  color: #667085;
  font-size: 14px;
}

.lp-runtime-screen-state--error {
  color: rgb(var(--color-danger-base));
}

.lp-runtime-sidebar {
  position: relative;
  z-index: 20;
  flex: 0 0 var(--lp-sidebar-width);
  width: var(--lp-sidebar-width);
  min-width: var(--lp-sidebar-width);
  height: 100%;
  overflow: visible;
  border-inline-end: 1px solid #e4e9ed;
  background: #ffffff;
  transition:
    width 180ms ease,
    min-width 180ms ease,
    flex-basis 180ms ease;
}

.lp-view-collapsed .lp-runtime-sidebar {
  flex-basis: var(--lp-sidebar-collapsed-width);
  width: var(--lp-sidebar-collapsed-width);
  min-width: var(--lp-sidebar-collapsed-width);
  overflow: visible;
}

/* Override the globally loaded legacy LP rules, which use ID selectors with !important. */
#learning_path_main.lp-runtime-player #learning_path_left_zone.lp-runtime-sidebar {
  flex: 0 0 var(--lp-sidebar-width) !important;
  width: var(--lp-sidebar-width) !important;
  min-width: var(--lp-sidebar-width) !important;
  height: 100% !important;
  margin-inline-start: 0 !important;
  padding-top: 0 !important;
  overflow: visible !important;
}

#learning_path_main.lp-runtime-player.lp-view-collapsed #learning_path_left_zone.lp-runtime-sidebar {
  flex: 0 0 var(--lp-sidebar-collapsed-width) !important;
  width: var(--lp-sidebar-collapsed-width) !important;
  min-width: var(--lp-sidebar-collapsed-width) !important;
  margin-inline-start: 0 !important;
  overflow: visible !important;
}

.lp-view-collapsed .lp-runtime-sidebar-inner {
  display: none;
}

.lp-runtime-sidebar-inner {
  display: flex;
  height: 100%;
  flex-direction: column;
  overflow: hidden;
}

.lp-runtime-info {
  flex: 0 0 auto;
  padding: 80px 28px 26px;
  border-bottom: 1px solid #e4e9ed;
  text-align: center;
}

.lp-runtime-preview {
  display: block;
  width: min(180px, 86%);
  max-width: 180px;
  height: auto;
  max-height: 150px;
  margin: 0 auto 14px;
  border-radius: 16px;
  object-fit: contain;
}

.lp-runtime-preview-fallback {
  display: flex;
  min-height: 92px;
  align-items: center;
  justify-content: center;
  border: 1px solid rgb(var(--color-primary-base) / 0.18);
  background: rgb(var(--color-primary-base) / 0.08);
  color: rgb(var(--color-primary-base));
}

.lp-runtime-preview-fallback :deep(.mdi) {
  font-size: 48px;
}

.lp-runtime-author {
  width: 100%;
  max-width: 240px;
  margin: 0 auto 14px;
  overflow-wrap: anywhere;
  color: #374151;
  font-size: 13px;
  line-height: 1.45;
  text-align: start;
}

.lp-runtime-progress-track {
  display: block;
  width: 100%;
  height: 2px;
  overflow: hidden;
  border: 0;
  background: #e4e9ed;
  appearance: none;
}

.lp-runtime-progress-track::-webkit-progress-bar {
  background: #e4e9ed;
}

.lp-runtime-progress-track::-webkit-progress-value {
  background: rgb(var(--color-primary-base));
}

.lp-runtime-progress-track::-moz-progress-bar {
  background: rgb(var(--color-primary-base));
}

.lp-runtime-progress-label {
  margin-top: 8px;
  color: rgb(var(--color-primary-base));
  font-size: 11px;
  font-weight: 600;
  text-align: end;
}

.lp-runtime-time {
  display: flex;
  justify-content: space-between;
  gap: 8px;
  margin-top: 12px;
  color: #667085;
  font-size: 11px;
}

.lp-runtime-time strong {
  color: #344054;
  font-weight: 600;
}

.lp-runtime-toc {
  flex: 1 1 auto;
  min-height: 0;
  overflow-y: auto;
  background: #ffffff;
}

.lp-runtime-toc-title {
  padding: 14px 18px;
  border-bottom: 1px solid #edf0f2;
  color: #222222;
  font-size: 14px;
  font-weight: 700;
  text-align: center;
}

.lp-runtime-section,
.lp-runtime-item {
  display: flex;
  width: 100%;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  border: 0;
  border-bottom: 1px solid #edf0f2;
  background: #ffffff;
  color: #333333;
  text-align: start;
}

.lp-runtime-section {
  min-height: 46px;
  padding: 10px 18px;
  color: #222222;
  font-size: 14px;
  font-weight: 700;
}

.lp-runtime-section:not(:disabled) {
  cursor: pointer;
}

.lp-runtime-section:disabled {
  opacity: 1;
}

.lp-runtime-section-chevron {
  color: #667085;
}

.lp-runtime-item {
  min-height: 44px;
  padding-block: 0;
  padding-inline: 20px 18px;
  border-inline-start: 4px solid transparent;
  transition:
    background 150ms ease,
    color 150ms ease,
    border-color 150ms ease;
}

.lp-runtime-item:not(:disabled) {
  cursor: pointer;
}

.lp-runtime-item:not(:disabled):hover,
.lp-runtime-item--active {
  border-inline-start-color: rgb(var(--color-primary-base));
  background: rgb(var(--color-primary-base) / 0.1);
  color: rgb(var(--color-primary-base));
}

.lp-runtime-item--active {
  font-weight: 600;
}

.lp-runtime-item--disabled {
  cursor: not-allowed;
  color: #98a2b3;
}

.lp-runtime-item-main {
  display: flex;
  min-width: 0;
  flex: 1 1 auto;
  align-items: center;
  gap: 10px;
}

.lp-runtime-item-type {
  flex: 0 0 18px;
}

.lp-runtime-item-title {
  min-width: 0;
  overflow: hidden;
  font-size: 14px;
  line-height: 1.35;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.lp-runtime-status,
.lp-runtime-status-placeholder {
  display: inline-flex;
  width: 18px;
  min-width: 18px;
  align-items: center;
  justify-content: center;
}

.lp-runtime-status--completed {
  color: rgb(var(--color-success-base));
}

.lp-runtime-status--failed {
  color: rgb(var(--color-danger-base));
}

.lp-runtime-status--locked {
  color: #98a2b3;
}

.lp-runtime-level-1 {
  padding-inline-start: 34px;
}

.lp-runtime-level-2 {
  padding-inline-start: 48px;
}

.lp-runtime-level-3 {
  padding-inline-start: 62px;
}

.lp-runtime-level-4 {
  padding-inline-start: 76px;
}

.lp-runtime-level-5 {
  padding-inline-start: 90px;
}

.lp-runtime-content {
  position: relative;
  min-width: 0;
  height: 100%;
  flex: 1 1 auto;
  overflow: hidden;
  padding-block: 20px;
  padding-inline: 38px 30px;
  background: #ffffff;
  box-sizing: border-box;
}

.lp-view-collapsed .lp-runtime-content {
  padding-inline-start: 34px;
}

#learning_path_main.lp-runtime-player #learning_path_right_zone.lp-runtime-content {
  flex: 1 1 auto !important;
  width: auto !important;
  min-width: 0 !important;
  height: 100% !important;
  margin-inline-start: 0 !important;
  padding-block: 20px !important;
  padding-inline: 38px 30px !important;
  overflow: hidden !important;
}

#learning_path_main.lp-runtime-player.lp-view-collapsed #learning_path_right_zone.lp-runtime-content {
  margin-inline-start: 0 !important;
  padding-inline-start: 34px !important;
}

.lp-runtime-content--reporting,
#learning_path_main.lp-runtime-player #learning_path_right_zone.lp-runtime-content--reporting {
  overflow-y: auto !important;
}

.lp-runtime-content--impress,
#learning_path_main.lp-runtime-player #learning_path_right_zone.lp-runtime-content--impress {
  padding: 0 !important;
  background: #bebebe;
}

.lp-runtime-impress-mode .lp-runtime-menu {
  z-index: 180;
}

.lp-runtime-content-stage {
  position: relative;
  display: block;
  width: 100% !important;
  max-width: none !important;
  height: 100%;
  min-width: 0;
  min-height: 0;
  overflow: hidden;
  box-sizing: border-box;
}

.lp-runtime-iframe,
.lp-runtime-video {
  display: block;
  width: 100% !important;
  min-width: 100% !important;
  max-width: none !important;
  height: 100% !important;
  min-height: 100% !important;
  max-height: none !important;
  margin: 0 !important;
  padding: 0 !important;
  box-sizing: border-box;
}

.lp-runtime-iframe {
  border: 0;
  background: #ffffff;
}

.lp-runtime-content-stage--manual-validation {
  display: flex;
  flex-direction: column;
}

.lp-runtime-content-stage--manual-validation .lp-runtime-iframe {
  flex: 1 1 auto;
  height: auto !important;
  min-height: 0 !important;
}

.lp-runtime-manual-validation {
  display: flex;
  flex: 0 0 auto;
  align-items: center;
  justify-content: center;
  gap: 16px;
  padding: 16px;
  border-top: 1px solid #e5e7eb;
  background: #ffffff;
}

.lp-runtime-external-link-fallback {
  display: flex;
  width: 100%;
  height: 100%;
  min-height: 0;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 12px;
  padding: 32px;
  box-sizing: border-box;
  text-align: center;
  background: #ffffff;
}

.lp-runtime-external-link-fallback p {
  margin: 0;
}

.lp-runtime-external-link-open {
  margin-top: 4px;
  font-weight: 600;
  color: var(--color-primary, #1f6fb2);
  text-decoration: underline;
}

.lp-runtime-video {
  object-fit: contain;
}

.lp-runtime-video-next-overlay {
  position: absolute;
  inset: 0;
  z-index: 140;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 24px;
  background: rgb(15 23 42 / 45%);
}

.lp-runtime-video-next-card {
  display: flex;
  width: min(420px, 100%);
  flex-direction: column;
  align-items: center;
  gap: 14px;
  padding: 24px;
  border: 1px solid rgb(255 255 255 / 25%);
  border-radius: 18px;
  background: rgb(255 255 255 / 96%);
  box-shadow: 0 20px 50px rgb(15 23 42 / 35%);
  color: #111827;
  text-align: center;
}

.lp-runtime-video-next-card strong {
  font-size: 20px;
}

.lp-runtime-video-next-actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: 8px;
}

.lp-runtime-loader {
  position: absolute;
  top: 50%;
  left: 50%;
  z-index: 20;
  padding: 4px 8px;
  border: 1px solid #e6d95c;
  background: #fffbd2;
  color: #667085;
  font-size: 11px;
  transform: translate(-50%, -50%);
}

.lp-runtime-menu {
  position: fixed;
  top: 20px;
  z-index: 150;
}

.lp-runtime-menu--left {
  left: 14px;
}

.lp-runtime-menu--right {
  right: 14px;
}

.lp-runtime-menu--middle {
  top: 50%;
  transform: translateY(-50%);
}

:deep(#lp-runtime-menu-toggle.p-button) {
  width: 40px;
  height: 40px;
  border: 1px solid rgba(15, 23, 42, 0.06);
  border-radius: 10px;
  background: #ffffff;
  color: rgb(var(--color-primary-base));
  box-shadow: 0 2px 10px rgba(15, 23, 42, 0.08);
}

.lp-runtime-menu-panel {
  position: absolute;
  top: 48px;
  left: 0;
  width: 166px;
  overflow: hidden;
  border: 1px solid #e4e9ed;
  border-radius: 10px;
  background: #ffffff;
  box-shadow: 0 10px 24px rgba(15, 23, 42, 0.14);
}

.lp-runtime-menu--right .lp-runtime-menu-panel {
  right: 0;
  left: auto;
}

.lp-runtime-menu-link {
  display: flex;
  min-height: 40px;
  align-items: center;
  gap: 10px;
  padding: 0 16px;
  color: #333333;
  font-size: 13px;
  text-decoration: none;
}

button.lp-runtime-menu-link {
  width: 100%;
}

.lp-runtime-menu-link:hover {
  background: #f8fafc;
  color: rgb(var(--color-primary-base));
}

.lp-runtime-collapse {
  position: fixed;
  top: 42px;
  inset-inline-start: var(--lp-sidebar-width);
  z-index: 1000;
  display: inline-flex;
  width: 40px;
  height: 40px;
  align-items: center;
  justify-content: center;
  margin: 0;
  padding: 0;
  pointer-events: auto;
  transform: translateX(-50%);
  transition: inset-inline-start 180ms ease;
}

.lp-view-collapsed .lp-runtime-collapse,
.lp-runtime-collapse--closed {
  inset-inline-start: var(--lp-sidebar-collapsed-width);
}

:deep(#lp-runtime-collapse-button.p-button) {
  position: relative;
  z-index: 1;
  display: inline-flex;
  width: 40px;
  min-width: 40px;
  height: 40px;
  padding: 0;
  overflow: visible;
  align-items: center;
  justify-content: center;
  border: 1px solid #e4e9ed;
  border-radius: 999px;
  background: #ffffff;
  color: rgb(var(--color-primary-base));
  box-shadow: 0 2px 10px rgba(15, 23, 42, 0.08);
  pointer-events: auto;
}

.lp-runtime-navigation {
  position: absolute;
  top: 20px;
  inset-inline-end: 22px;
  z-index: 120;
  display: inline-flex;
  overflow: hidden;
  border-radius: 10px;
  box-shadow: 0 2px 8px rgba(15, 23, 42, 0.12);
}

:deep(#lp-runtime-navigation-previous.p-button),
:deep(#lp-runtime-navigation-next.p-button) {
  width: 40px;
  height: 40px;
  border-radius: 0;
  box-shadow: none;
}

:deep(#lp-runtime-navigation-previous.p-button) {
  border-inline-end: 1px solid rgb(255 255 255 / 0.32);
}

.lp-runtime-audio {
  position: absolute;
  bottom: 16px;
  left: 50%;
  z-index: 130;
  width: min(520px, calc(100% - 64px));
  padding: 8px;
  border: 1px solid #e4e9ed;
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.96);
  box-shadow: 0 4px 16px rgba(15, 23, 42, 0.14);
  transform: translateX(-50%);
}

.lp-runtime-audio audio {
  display: block;
  width: 100%;
  height: 40px;
}

.lp-runtime-next-learning-path {
  position: absolute;
  top: 22px;
  left: 50%;
  z-index: 110;
  display: inline-flex;
  min-height: 36px;
  align-items: center;
  gap: 6px;
  padding: 0 14px;
  border-radius: 8px;
  background: rgb(var(--color-primary-base));
  color: #ffffff;
  font-size: 13px;
  font-weight: 600;
  text-decoration: none;
  transform: translateX(-50%);
}

@media (max-width: 767px) {
  .lp-runtime-player {
    --lp-sidebar-width: 100vw;
    --lp-sidebar-collapsed-width: 0px;
  }

  .lp-runtime-sidebar {
    position: absolute;
    z-index: 110;
  }

  .lp-view-collapsed .lp-runtime-sidebar {
    width: 0;
    min-width: 0;
    border-inline-end: 0;
  }

  .lp-runtime-collapse,
  .lp-view-collapsed .lp-runtime-collapse,
  .lp-runtime-collapse--closed {
    top: 42px;
    inset-inline-start: auto;
    inset-inline-end: 12px;
    transform: none;
  }

  .lp-runtime-native .lp-runtime-collapse {
    top: 16px;
    inset-inline-end: 112px;
  }

  .lp-runtime-navigation {
    top: 16px;
    inset-inline-end: 16px;
  }

  .lp-runtime-audio {
    bottom: 12px;
    width: calc(100% - 24px);
  }

  .lp-runtime-content,
  .lp-view-collapsed .lp-runtime-content {
    padding: 12px;
  }

  #learning_path_main.lp-runtime-player.lp-runtime-native
    #learning_path_right_zone.lp-runtime-content:not(.lp-runtime-content--impress):not(.lp-runtime-content--reporting) {
    padding-block: 64px 12px !important;
    padding-inline: 12px !important;
  }
}

.lp-ai-learning-helper-trigger {
  position: fixed !important;
  z-index: 2147482000;
  width: 48px;
  height: 48px;
  border-radius: 999px !important;
  box-shadow: 0 8px 24px rgb(0 0 0 / 20%);
}
</style>
