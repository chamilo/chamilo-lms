<template>
  <div v-if="isAdminOrTeacher">
    <SectionHeader :title="t('Projects')">
      <BaseButton
        :label="t('New project')"
        icon="plus"
        type="success"
        @click="openCreate()"
      />
    </SectionHeader>

    <div class="grid items-start gap-x-4 md:grid-cols-3">
      <BaseInputText
        id="search"
        v-model="q"
        :label="t('Search for projects...')"
        name="search"
      />
      <BaseSelect
        id="blog-project-sort"
        v-model="sort"
        :label="t('Sort by')"
        :options="sortOptions"
        name="sort"
      />
      <BaseCheckbox
        id="visible-filter"
        v-model="onlyVisible"
        :label="t('Only visible')"
        name="visible-filter"
      />
    </div>

    <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
      <div
        v-for="proj in filtered"
        :key="proj.id"
        class="flex flex-col gap-2 rounded-xl border border-gray-25 bg-white p-4"
      >
        <div class="flex items-start justify-between gap-2">
          <BaseAppLink
            :to="{ name: 'BlogPosts', params: { ...$route.params, blogId: proj.id }, query: $route.query }"
            class="min-w-0 font-semibold"
          >
            {{ proj.title }}
          </BaseAppLink>
          <BaseTag
            v-if="!proj.visible"
            :label="t('Hidden')"
            type="neutral"
          />
        </div>

        <div
          v-if="proj.subtitle"
          class="truncate text-gray-90"
        >
          {{ proj.subtitle }}
        </div>

        <div class="text-caption text-gray-90">{{ t("Created") }}: {{ formatDate(proj.createdAt) }}</div>

        <div class="mt-auto flex items-center justify-between gap-2">
          <span class="flex min-w-0 items-center gap-1 text-caption text-gray-90">
            <BaseIcon
              icon="account"
              size="small"
            />
            <span class="truncate">{{ proj.owner?.name }}</span>
          </span>

          <div class="flex shrink-0">
            <BaseButton
              :label="t('Open')"
              :route="{ name: 'BlogPosts', params: { ...$route.params, blogId: proj.id }, query: $route.query }"
              icon="link-external"
              only-icon
              size="small"
              type="primary-text"
            />
            <BaseButton
              :label="t('Rename')"
              icon="edit"
              only-icon
              size="small"
              type="secondary-text"
              @click="openRename(proj)"
            />
            <BaseButton
              :icon="proj.visible ? 'eye-on' : 'eye-off'"
              :label="proj.visible ? t('Hide') : t('Show')"
              only-icon
              size="small"
              type="secondary-text"
              @click="toggleVisibility(proj)"
            />
            <BaseButton
              :label="t('Delete')"
              icon="delete"
              only-icon
              size="small"
              type="danger-text"
              @click="remove(proj)"
            />
          </div>
        </div>
      </div>
    </div>

    <div class="mt-4 text-end text-caption text-gray-90">{{ t("Total") }}: {{ total }}</div>

    <!-- DIALOGS -->
    <ProjectCreateDialog
      :key="createDialogKey"
      v-model:isVisible="showCreate"
      @submitted="createProject"
    />
    <BaseDialog
      v-model:isVisible="showRename"
      :style="{ width: '520px' }"
      :title="t('Rename project')"
      header-icon="pencil"
    >
      <BaseInputText
        id="rename"
        v-model="renameTitle"
        :form-submitted="renameSubmitted"
        :error-text="t('This field is required')"
        :is-invalid="renameSubmitted && !renameTitle.trim()"
        :label="t('New title')"
        name="title"
      />
      <template #footer>
        <BaseButton
          :label="t('Save')"
          icon="save"
          type="success"
          @click="saveRename"
        />
      </template>
    </BaseDialog>
  </div>

  <!-- FALLBACK FOR UNAUTHORIZED USERS -->
  <BaseMessage
    v-else
    :title="t('Access denied')"
    type="danger"
  >
    {{ t("You need to be a admin or teacher to manage projects.") }}
  </BaseMessage>
</template>

<script setup>
import { computed, onMounted, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseDialog from "../../components/basecomponents/BaseDialog.vue"
import ProjectCreateDialog from "../../components/blog/ProjectCreateDialog.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import service from "../../services/blogs"
import { useSecurityStore } from "../../store/securityStore"
import { RESOURCE_LINK_DRAFT } from "../../constants/entity/resourcelink"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseIcon from "../../components/basecomponents/BaseIcon.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import BaseTag from "../../components/basecomponents/BaseTag.vue"

const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const route = useRoute()

// Access control
const securityStore = useSecurityStore()
const isAdminOrTeacher = computed(() => securityStore.isAdmin || securityStore.isTeacher)

// Parent node and default link list (created as draft). The course context
// (cid/sid/gid) is derived server-side from the gated session course, so the
// link list only carries the visibility.
const parentResourceNodeId = ref(Number(route.params.node))
const resourceLinkList = ref([{ visibility: RESOURCE_LINK_DRAFT }])

// UI state
const q = ref("")
const sort = ref("createdAt:desc")
const onlyVisible = ref(false)
const rows = ref([])
const total = ref(0)
const showCreate = ref(false)
const showRename = ref(false)
const renameTarget = ref(null)
const renameTitle = ref("")
const renameSubmitted = ref(false)
const createDialogKey = ref(0)

const sortOptions = computed(() => [
  { label: t("Newest first"), value: "createdAt:desc" },
  { label: t("Oldest first"), value: "createdAt:asc" },
  { label: t("Title A–Z"), value: "title:asc" },
  { label: t("Title Z–A"), value: "title:desc" },
])

function formatDate(iso) {
  try {
    return new Date(iso).toLocaleDateString()
  } catch {
    return iso
  }
}

const filtered = computed(() => {
  let out = [...rows.value]
  if (q.value) out = out.filter((r) => r.title.toLowerCase().includes(q.value.toLowerCase()))
  if (onlyVisible.value) out = out.filter((r) => r.visible)
  const [f, d] = (sort.value || "createdAt:desc").split(":")
  out.sort((a, b) => (a[f] > b[f] ? 1 : -1) * (d === "desc" ? -1 : 1))
  return out
})

async function load() {
  if (!isAdminOrTeacher.value) return
  const res = await service.listProjects()
  rows.value = res.rows
  total.value = res.total
}

// Open/close dialogs
function openCreate() {
  // ensure a fresh form every time dialog opens
  createDialogKey.value++
  showCreate.value = true
}

async function createProject({ title, subtitle }) {
  await service.createProject({
    title,
    subtitle,
    parentResourceNode: parentResourceNodeId.value,
    resourceLinkList: resourceLinkList.value,
  })
  showCreate.value = false
  await load()
}

function openRename(p) {
  renameTarget.value = p
  renameTitle.value = p?.title || ""
  showRename.value = true
}
function closeRename() {
  showRename.value = false
}
watch(showRename, (v) => {
  if (!v) {
    renameSubmitted.value = false
    renameTarget.value = null
    renameTitle.value = ""
  }
})
async function saveRename() {
  renameSubmitted.value = true
  if (!renameTitle.value.trim() || !renameTarget.value) return
  await service.renameProject(renameTarget.value.id, renameTitle.value.trim())
  closeRename()
  await load()
}

// Visibility toggle (server handles the toggle and shortcut sync)
async function toggleVisibility(p) {
  await service.toggleProjectVisibility(p.id, !p.visible)
  await load()
}

// Ensure invisibility before delete so shortcut is removed server-side
async function ensureHiddenBeforeDelete(p) {
  if (p.visible) {
    await service.toggleProjectVisibility(p.id, false)
  }
}

/**
 * Asks for confirmation, then hides and deletes the project.
 *
 * @param {Object} p
 * @returns {void}
 */
function remove(p) {
  requireConfirmation({
    message: t("Delete this project? This action cannot be undone."),
    accept: async () => {
      await ensureHiddenBeforeDelete(p)
      await service.deleteProject(p.id)
      await load()
    },
  })
}

onMounted(load)
</script>
