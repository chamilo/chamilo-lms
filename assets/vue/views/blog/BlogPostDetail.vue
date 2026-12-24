<template>
  <div class="grid gap-8 lg:grid-cols-[2fr,1fr]">
    <div>
      <template v-if="!loading && post">
        <SectionHeader
          :show-student-view-button="false"
          :title="post.title"
          size="3"
        >
          <template v-if="canEditPost">
            <BaseButton
              :label="t('Edit')"
              icon="edit"
              only-icon
              type="secondary-text"
              @click="openEditPost"
            />
            <BaseButton
              :label="t('Delete')"
              icon="delete"
              only-icon
              type="danger-text"
              @click="confirmDeletePost"
            />
          </template>
        </SectionHeader>
        <div class="mb-4 text-caption text-gray-90">{{ t("By") }} {{ post.author }} · {{ formatDate(post.date) }}</div>

        <div
          class="prose max-w-none"
          dir="auto"
          v-html="sanitizeHtml(post.fullText)"
        ></div>

        <div
          v-if="post.attachments?.length"
          class="mt-6"
        >
          <SectionHeader
            :show-student-view-button="false"
            :title="t('Attachments')"
            size="4"
          />
          <ul class="space-y-1">
            <li
              v-for="a in post.attachments"
              :key="a.id"
              class="flex items-center gap-2 text-sm"
            >
              <BaseIcon
                icon="attachment"
                size="small"
              />
              <a
                :href="safeAttachmentHref(a.path)"
                target="_blank"
                rel="noopener"
                class="text-primary hover:underline"
                >{{ a.name }}</a
              >
              <span class="text-gray-90">({{ humanSize(a.size) }})</span>
            </li>
          </ul>
        </div>

        <!-- Rating block with floating picker -->
        <div class="mt-6 flex items-center gap-3 relative">
          <span
            class="text-body-2 text-gray-90"
            aria-live="polite"
          >
            {{ t("Rating") }}: {{ rating.average.toFixed(1) }} ★ ({{ rating.count }})
          </span>

          <!-- Trigger button to open the grid selector -->
          <div ref="triggerEl">
            <BaseButton
              :aria-expanded="showPicker ? 'true' : 'false'"
              :disabled="sendingRating"
              :label="t('Rate')"
              aria-haspopup="dialog"
              icon="star"
              size="small"
              type="primary"
              @click="togglePicker"
            />
          </div>

          <!-- Floating grid selector -->
          <div
            v-if="showPicker"
            ref="pickerEl"
            role="dialog"
            :aria-label="t('Select a score')"
            class="absolute z-20 mt-10 w-52 rounded-xl border border-gray-25 bg-white p-3 shadow-lg"
          >
            <div class="mb-2 text-caption text-gray-90">{{ t("Select a score") }} (1–{{ ratingScaleMax }})</div>
            <!-- 5x2 grid looks compact and not like pagination -->
            <div class="grid grid-cols-5 gap-2">
              <button
                v-for="n in ratingScaleMax"
                :key="n"
                type="button"
                class="h-9 rounded-lg border border-gray-25 text-body-2 transition hover:border-warning-border hover:bg-warning-light focus:outline-none focus:ring-2 focus:ring-warning"
                :class="{ 'border-warning-border bg-warning-light': hoverScore >= n }"
                :aria-label="`${t('Rate')} ${n}`"
                :disabled="sendingRating"
                @mouseenter="hoverScore = n"
                @mouseleave="hoverScore = 0"
                @click="rate(n)"
              >
                {{ n }}
              </button>
            </div>
            <div class="mt-3 flex justify-end">
              <BaseButton
                :label="t('Close')"
                icon="close"
                size="small"
                type="tertiary-alternative"
                @click="showPicker = false"
              />
            </div>
          </div>
        </div>
      </template>

      <Skeleton
        v-else-if="loading"
        height="10rem"
      />
    </div>

    <div>
      <SectionHeader
        :show-student-view-button="false"
        :title="t('Comments')"
        size="3"
      >
        <BaseButton
          :label="t('Add comment')"
          icon="comment"
          type="success"
          @click="openComment"
        />
      </SectionHeader>

      <Skeleton
        v-if="loadingComments"
        height="6rem"
      />
      <div
        v-else-if="!comments.length"
        class="text-gray-90"
      >
        {{ t("No comment") }}
      </div>
      <ul
        v-else
        class="divide-y divide-gray-25"
      >
        <li
          v-for="c in comments"
          :key="c.id"
          class="py-3"
        >
          <div class="flex items-start justify-between gap-2">
            <div class="text-sm whitespace-pre-wrap">{{ c.text }}</div>
            <div v-if="canEditComment(c)" class="shrink-0 flex gap-1">
              <BaseButton
                :label="t('Edit')"
                icon="edit"
                only-icon
                size="small"
                type="secondary-text"
                @click="openEditComment(c)"
              />
              <BaseButton
                :label="t('Delete')"
                icon="delete"
                only-icon
                size="small"
                type="danger-text"
                @click="confirmDeleteComment(c)"
              />
            </div>
          </div>
          <div class="mt-1 text-caption text-gray-90">— {{ c.author }} · {{ c.date }}</div>
        </li>
      </ul>
    </div>

    <CommentDialog
      v-if="showComment"
      @close="showComment=false"
      @submitted="onComment"
    />
    <CommentDialog
      v-if="showEditCommentDialog"
      :initialText="editCommentText"
      :dialogTitle="t('Edit Comment')"
      :confirmLabel="t('Save')"
      :headerIcon="'pencil'"
      @close="showEditCommentDialog=false"
      @submitted="onEditCommentSubmitted"
    />

    <PostCreateDialog
      v-if="showEditPost"
      mode="edit"
      :initialTitle="editTitle"
      :initialFullText="editText"
      :dialogTitle="t('Edit post')"
      :confirmLabel="t('Save')"
      :headerIcon="'pencil'"
      :showFiles="false"
      @close="showEditPost=false"
      @save="onEditPostSave"
    />
  </div>
</template>

<script setup>
import { sanitizeHtml } from "../../utils/sanitizeHtml"
import Skeleton from "primevue/skeleton"
import { onMounted, onBeforeUnmount, ref, computed } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import CommentDialog from "../../components/blog/CommentDialog.vue"
import PostCreateDialog from "../../components/blog/PostCreateDialog.vue"
import BaseIcon from "../../components/basecomponents/BaseIcon.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import service from "../../services/blogs"
import { useConfirmation } from "../../composables/useConfirmation"
import { useNotification } from "../../composables/notification"
import { useSecurityStore } from "../../store/securityStore"

const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const { showErrorNotification } = useNotification()
const route = useRoute()
const router = useRouter()
const blogId = Number(route.params.blogId)
const postId = Number(route.params.postId)

// Security / permissions
const securityStore = useSecurityStore()
const currentUserId = computed(() => securityStore.user?.id || null)
const isTeacherOrAdmin = computed(() => securityStore.isTeacher || securityStore.isAdmin)

// Data
const post = ref(null)
const comments = ref([])
const loading = ref(true)
const loadingComments = ref(true)
const showComment = ref(false)
const rating = ref({ average: 0, count: 0 })

// --- Rating popover state ---
const ratingScaleMax = 10 // change to 5 if you want a 5-star scale
const sendingRating = ref(false)
const showPicker = ref(false)
const triggerEl = ref(null)
const pickerEl = ref(null)
const hoverScore = ref(0)

// --- Edit post state ---
const showEditPost = ref(false)
const editTitle = ref("")
const editText = ref("")

// --- Edit comment state ---
const showEditCommentDialog = ref(false)
const editingComment = ref(null)
const editCommentText = ref("")

// Derived permissions
const canEditPost = computed(() => {
  const authorId = post.value?.authorId ?? post.value?.authorInfo?.id ?? null
  if (isTeacherOrAdmin.value) return true
  return authorId && currentUserId.value && authorId === currentUserId.value
})

function canEditComment(c) {
  const authorId = c.authorId ?? c.authorInfo?.id ?? null
  if (isTeacherOrAdmin.value) return true
  return authorId && currentUserId.value && authorId === currentUserId.value
}

// Close rating popover when clicking outside
function onDocClick(e) {
  const t = e.target
  if (!showPicker.value) return
  if (pickerEl.value?.contains(t) || triggerEl.value?.contains(t)) return
  showPicker.value = false
}
// Close with Esc
function onDocKey(e) {
  if (e.key === "Escape") showPicker.value = false
}

onMounted(() => {
  document.addEventListener("click", onDocClick, true)
  document.addEventListener("keydown", onDocKey, true)
})
onBeforeUnmount(() => {
  document.removeEventListener("click", onDocClick, true)
  document.removeEventListener("keydown", onDocKey, true)
})

function humanSize(bytes) {
  const u = ["B","KB","MB","GB"]
  let i = 0, n = bytes
  while (n > 1024 && i < u.length - 1) { n /= 1024; i++ }
  return `${n.toFixed(1)} ${u[i]}`
}
/**
 * Return the attachment path only when it is a same-origin absolute path, so a stored
 * "javascript:" or external URL is never used as a link.
 * @param {string} path
 * @returns {string|undefined}
 */
function safeAttachmentHref(path) {
  // Browsers read "/\host" like "//host", so both are protocol-relative.
  return typeof path === "string" && /^\/(?![/\\])/.test(path) ? path : undefined
}
function formatDate(d){
  try { return new Date(d).toLocaleString() } catch { return d }
}

// --- Loaders ---
async function load() {
  loading.value = true
  try {
    post.value = await service.getPostApi(postId)
  } finally { loading.value = false }
}
async function loadComments() {
  loadingComments.value = true
  try {
    comments.value = await service.listComments(postId)
  } finally { loadingComments.value = false }
}
async function loadRating() {
  rating.value = await service.getPostRating(blogId, postId)
}

onMounted(async () => {
  await load()
  await loadComments()
  await loadRating()
})

// --- New comment flow ---
function openComment(){ showComment.value = true }
async function onComment(payload){
  showComment.value = false
  await service.addComment(postId, { text: payload.text, blogId })
  await loadComments()
}

// --- Post edit/delete ---
function openEditPost() {
  editTitle.value = post.value?.title || ""
  editText.value  = post.value?.fullText || ""
  showEditPost.value = true
}
async function onEditPostSave({ title, fullText }) {
  try {
    await service.updatePost(postId, { title, fullText })
    showEditPost.value = false
    await load()
  } catch {
    showErrorNotification(t("Failed to update the post."))
  }
}
/**
 * Asks for confirmation, then deletes the post and returns to the list.
 *
 * @returns {void}
 */
function confirmDeletePost() {
  requireConfirmation({
    message: t("Delete this post? This action cannot be undone."),
    accept: async () => {
      try {
        await service.deletePost(postId)
        router.push({ name: "BlogPosts", params: route.params, query: route.query })
      } catch {
        showErrorNotification(t("Failed to delete the post."))
      }
    },
  })
}

// --- Comment edit/delete ---
function openEditComment(c) {
  editingComment.value = c
  editCommentText.value = c.text || ""
  showEditCommentDialog.value = true
}
async function onEditCommentSubmitted({ text }) {
  if (!editingComment.value) return
  try {
    await service.updateComment(editingComment.value.id, { comment: text })
    showEditCommentDialog.value = false
    editingComment.value = null
    await loadComments()
  } catch {
    showErrorNotification(t("Failed to update the comment."))
  }
}
/**
 * Asks for confirmation, then deletes the comment.
 *
 * @param {Object} c
 * @returns {void}
 */
function confirmDeleteComment(c) {
  requireConfirmation({
    message: t("Delete this comment?"),
    accept: async () => {
      try {
        await service.deleteComment(c.id)
        await loadComments()
      } catch {
        showErrorNotification(t("Failed to delete the comment."))
      }
    },
  })
}

// Toggle popover anchored to the trigger
function togglePicker(){
  if (sendingRating.value) return
  showPicker.value = !showPicker.value
}

// Send rating, clamp to scale, close popover and refresh
async function rate(score){
  if (sendingRating.value) return
  const s = Math.max(1, Math.min(ratingScaleMax, Number(score)))
  try {
    sendingRating.value = true
    await service.ratePost(blogId, postId, s)
    showPicker.value = false
    await loadRating()
  } finally {
    sendingRating.value = false
  }
}
</script>
