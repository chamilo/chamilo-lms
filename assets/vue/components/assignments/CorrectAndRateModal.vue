<template>
  <BaseDialog
    v-model:is-visible="visible"
    :style="{ width: '900px', maxWidth: '95vw' }"
    :title="t('Comments')"
    @hide="onHide"
  >
    <div class="space-y-6">
      <section>
        <SectionHeader
          :show-student-view-button="false"
          :title="props.item.publicationParent?.title || t('Original assignment')"
          size="3"
        />
        <div
          class="prose max-w-none text-body-2 text-gray-90"
          dir="auto"
          v-html="safeParentDescription"
        />
      </section>

      <!-- Student submission (text) -->
      <section v-if="(flags.allowText || isHtmlSubmissionFile) && submissionRaw">
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Student\'s submission')"
          size="3"
        >
          <span
            v-if="submissionHasFile"
            :title="submissionFilename"
            class="inline-flex items-center gap-2 text-caption text-gray-90"
          >
            <BaseIcon
              icon="attachment"
              size="small"
            />
            <span class="max-w-[280px] truncate">{{ submissionFilename }}</span>
          </span>
        </SectionHeader>

        <iframe
          v-if="isFullHtmlDocument"
          :srcdoc="submissionSrcDocSafe"
          :title="t('Student\'s submission')"
          class="min-h-[260px] w-full rounded border border-gray-25 bg-white"
          sandbox=""
        />

        <div
          v-else-if="isHtmlFragment"
          class="prose max-w-none text-body-2 text-gray-90"
          dir="auto"
          v-html="submissionHtmlSafe"
        />

        <div
          v-else
          class="whitespace-pre-wrap text-body-2 text-gray-90"
          v-text="submissionText"
        />
      </section>

      <!-- Files of the submission and of its correction -->
      <div
        v-if="props.item.downloadUrl || correctionTitle"
        class="flex flex-wrap items-center gap-2"
        data-testid="assignment-submission-files"
      >
        <BaseButton
          v-if="props.item.downloadUrl"
          :label="t('Download')"
          :to-url="props.item.downloadUrl"
          icon="download"
          size="small"
          type="primary-alternative"
        />
        <BaseButton
          v-if="correctionTitle && props.item.correctionDownloadUrl"
          :label="t('Correction')"
          :title="correctionTitle"
          :to-url="props.item.correctionDownloadUrl"
          icon="check"
          size="small"
          type="success"
        />
        <BaseButton
          v-if="correctionTitle && props.item.correctionDownloadUrl && !forceStudentView && !scoreLocked"
          :label="`${t('Delete')}: ${t('Correction')}`"
          icon="delete"
          size="small"
          type="danger"
          data-testid="assignment-delete-correction"
          @click="deleteCorrection"
        />
      </div>

      <!-- AI Task Grader -->
      <section v-if="canUseAiTaskGrader">
        <SectionHeader
          :show-student-view-button="false"
          :title="t('AI feedback')"
          size="3"
        >
          <BaseButton
            :disabled="!aiCanGenerate"
            :is-loading="aiBusy"
            :label="t('Generate')"
            icon="robot"
            size="small"
            type="primary"
            @click="runAiTaskGrader"
          />
        </SectionHeader>
        <p class="mb-4 text-body-2 text-gray-90">
          {{ t("AI can draft feedback and a suggested score before you send it.") }}
        </p>

        <BaseMessage
          :title="t('What will be sent to the AI')"
          class="mb-4"
          type="info"
        >
          <ul class="list-disc ps-5">
            <li>{{ t("Assignment title + instructions") }}</li>
            <li v-if="submissionHasText">{{ t("Student submission (text)") }}</li>
            <li v-else>{{ t("Student submission (text): none") }}</li>

            <li v-if="submissionHasFile">
              {{ t("Student attachment") }}: <b>{{ submissionFilename }}</b>
              <span v-if="submissionFileSupportedForAi"> ({{ t("supported") }})</span>
              <span v-else> ({{ t("not supported for document analysis") }})</span>
            </li>
            <li v-else>{{ t("Student attachment: none") }}</li>
          </ul>
        </BaseMessage>

        <BaseMessage
          v-if="aiBlockingReason || aiWarning"
          :type="aiBlockingReason ? 'danger' : 'warning'"
          class="mb-4"
        >
          {{ aiBlockingReason || aiWarning }}
        </BaseMessage>

        <div class="grid grid-cols-1 gap-x-4 md:grid-cols-3">
          <BaseSelect
            id="assignment-ai-provider"
            v-model="aiProvider"
            :disabled="aiBusy || providerOptions.length === 0"
            :is-invalid="providersLoaded && providerOptions.length === 0"
            :label="t('AI provider')"
            :message-text="
              providersLoaded && providerOptions.length === 0 ? t('No text AI providers available.') : null
            "
            :options="providerOptions"
            name="ai_provider"
            option-value="key"
          />

          <div class="md:col-span-2">
            <BaseTextArea
              id="assignment-ai-prompt"
              v-model="aiPrompt"
              :disabled="aiBusy"
              label="Prompt"
              name="ai_prompt"
              rows="4"
              @input="aiPromptDirty = true"
            />
            <p class="mb-4 text-caption text-gray-90">
              {{ t("Tip") }}: {{ t("You can edit the prompt before asking for feedback.") }}
              <template v-if="aiUsedMode">{{ t("Mode") }}: {{ aiUsedMode }}</template>
            </p>
          </div>
        </div>

        <!-- Result -->
        <div v-if="aiFeedback">
          <BaseTextArea
            id="assignment-ai-feedback"
            v-model="aiFeedback"
            :disabled="aiBusy"
            label="Result (you can apply it to the comment)"
            name="ai_feedback"
            rows="7"
          />

          <div class="flex flex-wrap items-center gap-2">
            <BaseTag
              v-if="aiSuggestedScore !== null"
              :label="`${t('Suggested score')}: ${aiSuggestedScore}`"
              type="info"
            />
            <BaseButton
              :disabled="aiBusy || !aiFeedback.trim()"
              :label="t('Apply to comment')"
              icon="arrow-down"
              size="small"
              type="secondary"
              @click="applyAiFeedbackToComment"
            />
            <BaseButton
              v-if="aiSuggestedScore !== null && !forceStudentView && !scoreLocked"
              :disabled="aiBusy"
              :label="t('Apply score')"
              icon="confirm"
              size="small"
              type="secondary"
              @click="applyAiScore"
            />
            <BaseButton
              :disabled="aiBusy"
              :label="t('Clear')"
              icon="close"
              size="small"
              type="tertiary-alternative"
              @click="clearAiFeedback"
            />
          </div>
        </div>
      </section>

      <!-- Correction -->
      <div>
        <BaseTextArea
          id="assignment-comment"
          v-model="comment"
          label="Comment"
          name="comment"
          rows="5"
        />

        <!-- AI-assisted flag for this correction (comment/file) -->
        <div
          v-if="canShowAiAssistedToggle"
          class="mb-4"
        >
          <BaseCheckbox
            id="ai-assisted-flag"
            :label="t('AI-assisted')"
            :model-value="aiAssistedRaw"
            name="ai_assisted"
            @update:model-value="onAiAssistedUserToggle"
          />
          <small class="text-caption text-gray-90">
            {{ t("This decision is saved with the correction (ExtraField) and cannot be changed later.") }}
          </small>
        </div>

        <!-- Skills linked to the assignment: a click gives the skill to the learner, or takes it back -->
        <div
          v-if="skills.length"
          class="mb-5 flex flex-wrap items-center gap-2"
          data-testid="assignment-skills"
        >
          <span class="text-body-2">{{ t("Skills") }}:</span>
          <BaseButton
            v-for="skill in skills"
            :key="skill.id"
            :aria-pressed="skill.acquired"
            :disabled="savingSkill"
            :icon="skill.acquired ? 'check' : 'close'"
            :label="skill.title"
            :type="skill.acquired ? 'success' : 'tertiary-alternative'"
            size="small"
            @click="toggleSkill(skill)"
          />
        </div>

        <BaseSelect
          v-if="!forceStudentView && !scoreLocked && scoreOptions.length"
          id="assignment-score-model"
          v-model="qualification"
          :label="t('Score')"
          :options="scoreOptions"
          name="qualification"
        />
        <!-- Not BaseInputNumber: the score needs one decimal at most and the locale of the platform -->
        <div
          v-else-if="!forceStudentView && !scoreLocked"
          class="field"
        >
          <FloatLabel variant="on">
            <InputNumber
              v-model="qualification"
              :locale="primeLocale"
              :max="maxQualification ?? undefined"
              :max-fraction-digits="1"
              :min="0"
              :min-fraction-digits="0"
              :step="0.1"
              :use-grouping="false"
              fluid
              input-id="qualification"
              name="qualification"
            />
            <label for="qualification">{{ t("Score") }}</label>
          </FloatLabel>
          <small v-if="maxHelpText">{{ maxHelpText }}</small>
        </div>
        <p
          v-else
          class="mb-5"
        >
          {{ t("Score") }}: {{ qualification ?? t("Not graded yet") }}
        </p>

        <template v-if="!forceStudentView">
          <BaseFileUpload
            id="assignment-attach-correction"
            :field-label="t('Attach file (optional)')"
            :help-text="t('Optional correction attachment (this is not the student\'s submission).')"
            :label="t('Upload file')"
            name="uploadFile"
            @file-removed="selectedFile = null"
            @file-selected="selectedFile = $event"
          />

          <BaseCheckbox
            v-if="props.flags.allowText"
            id="sendmail"
            v-model="sendMail"
            :disabled="teacherOnly"
            :label="t('Send mail to student')"
            name="sendMail"
          />

          <!-- Teacher-only (private) comment -->
          <BaseCheckbox
            id="assignment-teacher-only"
            v-model="teacherOnly"
            :label="t('Private (teachers only)')"
            name="teacherOnly"
          />
          <small
            v-if="teacherOnly"
            class="text-caption text-gray-90"
          >
            {{ t("The learner will not see this comment and will not be notified.") }}
          </small>
        </template>
      </div>

      <!-- Comments history -->
      <ul
        v-if="comments.length"
        class="divide-y divide-gray-20 border-t border-gray-20"
      >
        <li
          v-for="commentItem in comments"
          :key="commentItem['@id']"
          class="space-y-2 py-4"
        >
          <div class="flex items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-2">
              <span class="text-body-2 font-semibold">
                {{ commentItem.user?.fullName || commentItem.user?.fullname || "Unknown User" }}
              </span>

              <BaseTag
                v-if="commentItem.teacherOnly"
                :label="t('Private (teachers only)')"
                :title="t('Only the teachers of this course can see this comment')"
                icon="mdi mdi-lock-outline"
                type="warning"
              />

              <BaseTag
                v-if="commentItem.ai_assisted"
                :label="t('AI')"
                :title="t('AI-assisted')"
                icon="mdi mdi-robot"
                type="neutral"
              />
            </div>

            <div class="flex items-center gap-2">
              <span class="text-caption text-gray-90">
                {{ relativeDatetime(commentItem.sentAt) }}
              </span>
              <BaseButton
                v-if="canDeleteComment(commentItem)"
                :label="t('Delete comment')"
                icon="delete"
                only-icon
                size="small"
                type="danger-text"
                @click="deleteComment(commentItem)"
              />
            </div>
          </div>

          <p class="whitespace-pre-line text-body-2 text-gray-90">{{ commentItem.comment }}</p>
          <a
            v-if="commentItem.file && commentItem.downloadUrl"
            :href="commentItem.downloadUrl"
            class="inline-flex items-center gap-1 break-all text-primary hover:underline"
            target="_blank"
          >
            <BaseIcon
              icon="attachment"
              size="small"
            />
            {{ commentItem.file }}
          </a>
        </li>
      </ul>
    </div>

    <template #footer>
      <BaseButton
        id="assignment-send"
        :disabled="submitting"
        :label="t('Send')"
        icon="send"
        type="success"
        @click="submit"
      />
    </template>
  </BaseDialog>
</template>

<script setup>
import { ref, watch, computed } from "vue"
import { useNotification } from "../../composables/notification"
import { useConfirmation } from "../../composables/useConfirmation"
import { useI18n } from "vue-i18n"
import { useFormatDate } from "../../composables/formatDate"
import FloatLabel from "primevue/floatlabel"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseCheckbox from "../basecomponents/BaseCheckbox.vue"
import BaseDialog from "../basecomponents/BaseDialog.vue"
import BaseFileUpload from "../basecomponents/BaseFileUpload.vue"
import BaseIcon from "../basecomponents/BaseIcon.vue"
import BaseMessage from "../basecomponents/BaseMessage.vue"
import BaseSelect from "../basecomponents/BaseSelect.vue"
import BaseTag from "../basecomponents/BaseTag.vue"
import BaseTextArea from "../basecomponents/BaseTextArea.vue"
import SectionHeader from "../layout/SectionHeader.vue"
import assignmentService from "../../services/assignmentService"
import { useRoute, useRouter } from "vue-router"
import { useSecurityStore } from "../../store/securityStore"
import InputNumber from "primevue/inputnumber"
import DOMPurify from "dompurify"

// Settings gating
import { getCourseContext } from "../../utils/courseContext"
import { usePlatformConfig } from "../../store/platformConfig"
import { useCourseSettings } from "../../store/courseSettingStore"

const props = defineProps({
  modelValue: Boolean,
  item: Object,
  flags: {
    type: Object,
    default: () => ({ allowText: true }),
  },
  // Outside the assignment pages (e.g. the pending assignments list) the route has no :node.
  parentNodeId: {
    type: Number,
    default: null,
  },
})

const emit = defineEmits(["update:modelValue", "commentSent"])

const { t, locale } = useI18n()
const notification = useNotification()
const { requireConfirmation } = useConfirmation()
const visible = ref(false)
const comment = ref("")
const sendMail = ref(false)
const teacherOnly = ref(false)
const selectedFile = ref(null)
const qualification = ref(null)
const submitting = ref(false)
const route = useRoute()
const router = useRouter()
const routeParentNodeId = parseInt(route.params.node ?? "0", 10)
const parentResourceNodeId = computed(() => props.parentNodeId ?? routeParentNodeId)
const securityStore = useSecurityStore()
const platform = usePlatformConfig()
const isEditor = securityStore.isCourseAdmin || securityStore.isTeacher
// Reads the store rather than the URL: the state lives in the server session, and
// this was the one place that only matched the exact string "true", so ?isStudentView=1
// silently did nothing here.
const forceStudentView = computed(() => !isEditor || platform.isStudentViewActive)

// With work.block_assignment_score_edition, only an administrator changes a score already given or its correction.
const scoreLocked = computed(
  () =>
    platform.getSetting("work.block_assignment_score_edition") === "true" &&
    !securityStore.isAdmin &&
    Number(props.item?.qualification || 0) !== 0,
)

const correctionDeleted = ref(false)
const correctionTitle = computed(() => (correctionDeleted.value ? "" : String(props.item?.correctionTitle || "")))

/**
 * Asks for confirmation, then deletes the correction of the submission.
 */
function deleteCorrection() {
  requireConfirmation({
    accept: async () => {
      try {
        await assignmentService.deleteCorrection(props.item.iid)
        correctionDeleted.value = true
        notification.showSuccessNotification(t("Deleted"))
        emit("commentSent")
      } catch (e) {
        notification.showErrorNotification(e)
      }
    },
  })
}

const skills = ref([])
const savingSkill = ref(false)
// Scores of the score model of the course, when it has one: they replace the free score.
const scoreOptions = ref([])

async function loadCorrectionOptions() {
  skills.value = []
  scoreOptions.value = []
  if (forceStudentView.value) return
  try {
    const options = await assignmentService.getCorrectionOptions(props.item.iid)
    skills.value = options.skills
    scoreOptions.value = options.scoreOptions.map(({ label, value }) => ({ label: `${t(label)} (${value})`, value }))
  } catch (e) {
    notification.showErrorNotification(e)
  }
}

async function toggleSkill(skill) {
  savingSkill.value = true
  try {
    const response = await assignmentService.setSubmissionSkill(props.item.iid, skill.id, !skill.acquired)
    skills.value = response.skills
  } catch (e) {
    notification.showErrorNotification(e)
  } finally {
    savingSkill.value = false
  }
}

const { relativeDatetime } = useFormatDate()
const comments = ref([])

const currentUserId = computed(() => securityStore.user?.id ?? null)

function canDeleteComment(commentItem) {
  const authorId = commentItem.user?.id ?? null
  return authorId !== null && authorId === currentUserId.value
}

/**
 * Asks for confirmation, then deletes a comment of the current user.
 *
 * @param {Object} commentItem
 */
function deleteComment(commentItem) {
  requireConfirmation({
    message: t("Are you sure you want to delete this comment?"),
    accept: async () => {
      try {
        await assignmentService.deleteComment(commentItem.iid)
        comments.value = comments.value.filter((c) => c.iid !== commentItem.iid)
      } catch (e) {
        notification.showErrorNotification(e)
      }
    },
  })
}

const aiAssistedRaw = ref(false)
const aiAssistedDirty = ref(false)
const canShowAiAssistedToggle = computed(() => !forceStudentView.value)

function onAiAssistedUserToggle(val) {
  aiAssistedDirty.value = true
  aiAssistedRaw.value = !!val
}

function autoMarkAiAssisted() {
  if (!aiAssistedDirty.value) {
    aiAssistedRaw.value = true
  }
}

// ----------------------------
// Sanitization helpers
// ----------------------------
const sanitizeHtml = (html, options = {}) => {
  return DOMPurify.sanitize(html ?? "", {
    ADD_ATTR: ["target", "rel"],
    ...options,
  })
}

const safeParentDescription = computed(() => {
  return sanitizeHtml(props.item?.publicationParent?.description ?? "")
})

// ----------------------------
// Submission rendering helpers
// ----------------------------
const htmlFilePreview = ref("")
const submissionRaw = computed(() => htmlFilePreview.value || String(props.item?.description || ""))

const isFullHtmlDocument = computed(() => {
  const s = submissionRaw.value.trim().toLowerCase()
  return s.startsWith("<!doctype html") || s.startsWith("<html")
})

const isHtmlFragment = computed(() => {
  const s = submissionRaw.value
  return !isFullHtmlDocument.value && /<\/?[a-z][\s\S]*>/i.test(s)
})

const submissionSrcDoc = computed(() => submissionRaw.value || "")
const submissionHtml = computed(() => submissionRaw.value || "")
const submissionText = computed(() => submissionRaw.value || "")

const submissionSrcDocSafe = computed(() => {
  return sanitizeHtml(submissionSrcDoc.value || "", { WHOLE_DOCUMENT: true })
})

const submissionHtmlSafe = computed(() => {
  return sanitizeHtml(submissionHtml.value || "")
})

// ----------------------------
// Student attachment detection (best-effort)
// ----------------------------
const submissionFilename = computed(() => {
  const v =
    props.item?.title ||
    props.item?.file ||
    props.item?.fileName ||
    props.item?.filename ||
    props.item?.documentName ||
    props.item?.originalName ||
    ""
  return String(v || "").trim()
})

const submissionExt = computed(() => {
  const name = submissionFilename.value
  const idx = name.lastIndexOf(".")
  if (idx <= 0) return ""
  return name.substring(idx + 1).toLowerCase()
})

const submissionHasFile = computed(() => submissionFilename.value.length > 0 && submissionExt.value.length > 0)
const isHtmlSubmissionFile = computed(() => ["html", "htm"].includes(submissionExt.value))

const submissionHasText = computed(() => {
  const txt = submissionRaw.value
  return typeof txt === "string" && txt.trim().length > 0
})

// Keep this list aligned with backend document support.
const AI_SUPPORTED_DOC_EXTS = ["pdf", "txt", "md", "markdown", "html", "htm", "json", "xml", "yaml", "yml", "csv"]
const AI_IMAGE_EXTS = ["jpg", "jpeg", "png", "gif", "webp", "bmp", "tif", "tiff"]

const submissionFileIsImage = computed(() => AI_IMAGE_EXTS.includes(submissionExt.value))
const submissionFileSupportedForAi = computed(() => AI_SUPPORTED_DOC_EXTS.includes(submissionExt.value))

// ----------------------------
// Score helpers
// ----------------------------
const primeLocale = computed(() => {
  const l = String(locale.value || "en").toLowerCase()
  if (l.startsWith("fr")) return "fr-FR"
  if (l.startsWith("es")) return "es-ES"
  if (l.startsWith("pt")) return "pt-BR"
  return "en-US"
})

const maxQualification = computed(() => {
  const raw = props.item?.publicationParent?.qualification
  if (raw === null || raw === undefined || raw === "") return null

  const n = Number(raw)
  if (!Number.isFinite(n) || n <= 0) return null
  return n
})

const maxHelpText = computed(() => {
  if (maxQualification.value === null) return null
  return `${t("Max score")}: ${maxQualification.value}`
})

// ----------------------------
// AI Task Grader state
// ----------------------------
const courseSettingsStore = useCourseSettings()

const providers = ref([])
const providersLoaded = ref(false)
const aiProvider = ref("") // provider key
const aiPrompt = ref("")
const aiPromptDirty = ref(false)
const aiFeedback = ref("")
const aiSuggestedScore = ref(null)
const aiBusy = ref(false)

const aiUsedMode = ref("") // "text" | "document" (from backend response)

const aiHelpersEnabled = computed(() => {
  return String(platform.getSetting("ai_helpers.enable_ai_helpers")) === "true"
})

const taskGraderEnabled = computed(() => {
  const v = courseSettingsStore?.getSetting?.("task_grader")
  return String(v) === "true"
})

const canUseAiTaskGrader = computed(() => {
  return !!(!forceStudentView.value && aiHelpersEnabled.value && taskGraderEnabled.value)
})

// Normalize providers from API:
// - Old format: ["openai", "mistral"]
// - New format: [{key,label}, ...]
const providerOptions = computed(() => {
  const raw = Array.isArray(providers.value) ? providers.value : []
  return raw
    .map((p) => {
      if (typeof p === "string") {
        const s = p.trim()
        return s ? { key: s, label: s } : null
      }
      const key = String(p?.key || p?.name || p?.id || "").trim()
      const label = String(p?.label || p?.name || p?.key || key).trim()
      if (!key) return null
      return { key, label: label || key }
    })
    .filter(Boolean)
})

const aiBlockingReason = computed(() => {
  if (!canUseAiTaskGrader.value) return ""

  const hasText = submissionHasText.value
  const hasFile = submissionHasFile.value

  if (hasText) return ""
  if (!hasFile) {
    return "AI cannot generate feedback because the student submission contains no text and no attachment was detected."
  }

  if (submissionFileIsImage.value) {
    return "AI cannot generate feedback because the student submission is an image. Ask the student to upload a PDF or paste text."
  }

  if (!submissionFileSupportedForAi.value) {
    return `AI cannot generate feedback because the attached file type (.${submissionExt.value}) is not supported. Ask the student to upload a PDF or paste text.`
  }

  return ""
})

const aiWarning = computed(() => {
  if (!canUseAiTaskGrader.value) return ""

  if (submissionHasFile.value && submissionFileSupportedForAi.value) {
    return "Tip: PDF works best for document analysis. Text files are accepted but may provide less context than a well-formatted PDF."
  }

  if (submissionHasText.value && submissionHasFile.value && !submissionFileSupportedForAi.value) {
    return `Note: Attachment (.${submissionExt.value}) will not be analyzed as a document. Only the text submission will be used.`
  }

  return ""
})

const aiCanGenerate = computed(() => {
  if (!canUseAiTaskGrader.value) return false
  if (aiBusy.value) return false
  if (providerOptions.value.length === 0) return false
  if (!aiProvider.value) return false
  if (!aiPrompt.value.trim()) return false
  if (aiBlockingReason.value) return false
  return true
})

async function loadAiProviders() {
  try {
    const res = await assignmentService.getAiTextProviders()
    providers.value = res?.providers || []
    aiProvider.value = providerOptions.value[0]?.key || ""
  } catch (err) {
    notification.showErrorNotification(err)
    providers.value = []
    aiProvider.value = ""
  } finally {
    providersLoaded.value = true
  }
}

async function loadDefaultAiPrompt() {
  try {
    const res = await assignmentService.getAiTaskGraderDefaultPrompt(props.item?.iid, {
      language: locale.value || "en",
    })

    if (!aiPromptDirty.value && res?.prompt) {
      aiPrompt.value = res.prompt
    }
  } catch (err) {
    console.warn("[Assignments][AI] Failed to load default prompt", err)
    if (!aiPromptDirty.value) {
      aiPrompt.value =
        "You are an assignment grader.\nProvide constructive feedback and actionable improvements.\nAt the end, add a final line exactly like: SCORE: <number> (0 to N/A).\nReturn plain text only."
    }
  }
}

async function runAiTaskGrader() {
  if (!canUseAiTaskGrader.value || aiBusy.value) return

  // Front-end safety check (backend still validates).
  if (aiBlockingReason.value) {
    notification.showErrorNotification(aiBlockingReason.value)
    return
  }

  aiBusy.value = true
  aiSuggestedScore.value = null
  aiUsedMode.value = ""

  try {
    const res = await assignmentService.aiTaskGrade(props.item?.iid, {
      ai_provider: aiProvider.value,
      language: locale.value || "en",
      mode: "auto",
      prompt: aiPrompt.value,
    })

    if (!res?.success) {
      const msg = String(res?.message || "AI task grading failed.")
      notification.showErrorNotification(msg)
      return
    }

    aiFeedback.value = String(res.feedback || "").trim()
    aiSuggestedScore.value = res.suggestedScore ?? null
    aiUsedMode.value = String(res.mode || "").trim()

    // Auto-mark only if user did not manually change the checkbox.
    autoMarkAiAssisted()

    notification.showSuccessNotification(t("Generate"))
  } catch (err) {
    console.warn("[Assignments][AI] Task grader request failed", err)
    notification.showErrorNotification("AI task grading failed.")
  } finally {
    aiBusy.value = false
  }
}

function applyAiFeedbackToComment() {
  const txt = aiFeedback.value.trim()
  if (!txt) return
  comment.value = txt

  // Auto-mark only if user did not manually change the checkbox.
  autoMarkAiAssisted()
}

function applyAiScore() {
  const v = Number(aiSuggestedScore.value)

  if (!Number.isFinite(v)) {
    notification.showErrorNotification(t("Invalid suggested score from AI."))
    return
  }

  qualification.value = v
  notification.showSuccessNotification(t("Score updated successfully"))

  // Auto-mark only if user did not manually change the checkbox.
  autoMarkAiAssisted()

  // Focus the score input (best effort).
  requestAnimationFrame(() => {
    const el = document.getElementById("qualification")
    el?.scrollIntoView?.({ behavior: "smooth", block: "center" })
    el?.focus?.()
  })
}

function clearAiFeedback() {
  aiFeedback.value = ""
  aiSuggestedScore.value = null
  aiUsedMode.value = ""
}

// The file is read through a teacher-authorized JSON endpoint; never render
// a student's raw HTML file from the course origin in an unsandboxed frame.
let htmlPreviewRequest = 0
watch(
  () => [props.modelValue, props.item?.iid],
  async ([isOpen, id]) => {
    const requestId = ++htmlPreviewRequest
    htmlFilePreview.value = ""
    if (!isOpen || !id || !isHtmlSubmissionFile.value) return
    // The server only renders the file to its author and the teachers: a classmate reads the text, or downloads it.
    if (forceStudentView.value && props.item.user && props.item.user.id !== currentUserId.value) return

    try {
      const preview = await assignmentService.getSubmissionHtmlPreview(id)
      if (requestId === htmlPreviewRequest && props.modelValue && props.item?.iid === id) {
        htmlFilePreview.value = String(preview?.html || "")
      }
    } catch (error) {
      if (requestId === htmlPreviewRequest) {
        notification.showErrorNotification(error)
      }
    }
  },
)

// ----------------------------
// Modal lifecycle
// ----------------------------
watch(
  () => props.modelValue,
  async (newVal) => {
    visible.value = newVal
    if (!newVal) return

    comment.value = ""
    correctionDeleted.value = false
    sendMail.value = false
    teacherOnly.value = false
    selectedFile.value = null

    // Reset AI-related state each time the modal opens.
    aiFeedback.value = ""
    aiSuggestedScore.value = null
    aiUsedMode.value = ""
    aiPromptDirty.value = false

    // Reset AI-assisted decision for this new correction.
    aiAssistedRaw.value = false
    aiAssistedDirty.value = false

    qualification.value =
      props.item?.qualification === null || props.item?.qualification === undefined || props.item?.qualification === ""
        ? null
        : Number(props.item.qualification)

    comments.value = []
    try {
      comments.value = await assignmentService.loadComments(props.item.iid)
    } catch (e) {
      notification.showErrorNotification(e)
    }

    await loadCorrectionOptions()

    if (canUseAiTaskGrader.value) {
      await loadAiProviders()
      await loadDefaultAiPrompt()
    }
  },
)

function onHide() {
  emit("update:modelValue", false)
}

function close() {
  emit("update:modelValue", false)
}

// With work.allow_redirect_to_main_page_after_work_upload, sending goes back to the assignments. Not from the list of
// the pending ones, which gives the node itself.
function closeAfterSending() {
  if (
    props.parentNodeId === null &&
    platform.getSetting("work.allow_redirect_to_main_page_after_work_upload") === "true"
  ) {
    router.push({ name: "AssignmentsList", params: { node: route.params.node }, query: getCourseContext() })
    return
  }
  close()
}

async function submit() {
  if (submitting.value) return
  submitting.value = true

  const trimmed = comment.value.trim()
  const hasComment = trimmed.length > 0
  const hasFile = !forceStudentView.value && !!selectedFile.value

  const currentQ =
    qualification.value === null || qualification.value === undefined || qualification.value === ""
      ? null
      : Number(qualification.value)

  const originalQ =
    props.item?.qualification === null || props.item?.qualification === undefined || props.item?.qualification === ""
      ? null
      : Number(props.item.qualification)

  const hasQualificationChange = !forceStudentView.value && currentQ !== originalQ

  if (!hasComment && !hasFile && !hasQualificationChange) {
    notification.showErrorNotification(t("Please add a comment, a grade or a file"))
    submitting.value = false
    return
  }

  if (!hasComment && !hasFile && hasQualificationChange) {
    try {
      const formData = new FormData()
      formData.append("submissionId", props.item.iid)
      formData.append("qualification", currentQ === null ? "" : String(currentQ))
      formData.append("ai_assisted_raw", aiAssistedRaw.value ? "1" : "0")

      await assignmentService.uploadComment(props.item.iid, parentResourceNodeId.value, formData, false)

      notification.showSuccessNotification(t("Score updated successfully"))
      emit("commentSent")
      closeAfterSending()
    } catch (e) {
      console.warn("[Assignments][CorrectAndRateModal] Failed to update score through correction endpoint", e)
      notification.showErrorNotification(e)
    } finally {
      submitting.value = false
    }
    return
  }

  try {
    const formData = new FormData()
    formData.append("submissionId", props.item.iid)
    if (!forceStudentView.value) {
      formData.append("qualification", currentQ === null ? "" : String(currentQ))
    }

    if (hasFile) {
      formData.append("uploadFile", selectedFile.value)
    }

    if (hasComment) {
      formData.append("comment", trimmed)
    }

    formData.append("ai_assisted_raw", aiAssistedRaw.value ? "1" : "0")

    // A private comment is never mailed: the server ignores sendMail for it as well.
    const isTeacherOnly = !forceStudentView.value && teacherOnly.value
    if (isTeacherOnly) {
      formData.append("teacherOnly", "1")
    }

    await assignmentService.uploadComment(
      props.item.iid,
      parentResourceNodeId.value,
      formData,
      sendMail.value && !isTeacherOnly,
    )

    notification.showSuccessNotification(t("Comment added successfully"))
    comment.value = ""
    teacherOnly.value = false
    selectedFile.value = null
    emit("commentSent")
    closeAfterSending()
  } catch (e) {
    console.warn("[Assignments][CorrectAndRateModal] Failed to submit comment/grade/file", e)
    notification.showErrorNotification(e)
  } finally {
    submitting.value = false
  }
}
</script>
