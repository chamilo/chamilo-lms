<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCard from "../../components/basecomponents/BaseCard.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTinyEditor from "../../components/basecomponents/BaseTinyEditor.vue"
import LpBuilderItemForm from "../../components/lp/LpBuilderItemForm.vue"
import LpBulkAuthorPriceForm from "../../components/lp/LpBulkAuthorPriceForm.vue"
import LpBuilderPrerequisiteForm from "../../components/lp/LpBuilderPrerequisiteForm.vue"
import LpBuilderResourceList from "../../components/lp/LpBuilderResourceList.vue"
import LpBuilderTree from "../../components/lp/LpBuilderTree.vue"
import LpCertificateForm from "../../components/lp/LpCertificateForm.vue"
import LpInlineDocumentForm from "../../components/lp/LpInlineDocumentForm.vue"
import LpInlineDocumentUpload from "../../components/lp/LpInlineDocumentUpload.vue"
import LpItemAudioForm from "../../components/lp/LpItemAudioForm.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import { useNotification } from "../../composables/notification"
import lpService from "../../services/lpService"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { requireConfirmation } = useConfirmation()
const { showErrorNotification, showSuccessNotification } = useNotification()

const RESOURCE_MIME_TYPE = "application/x-chamilo-lp-resource"
const FLOATING_DROP_TOP_OFFSET = 112

const loading = ref(true)
const saving = ref(false)
const savingOrder = ref(false)
const addingResourceKey = ref("")
const selectedExerciseIds = ref([])
const exerciseAddProgress = ref(null)
const builder = ref(null)
const tree = ref([])
const selectedId = ref(0)
const selectedSectionTargetId = ref(0)
const tocColumn = ref(null)
const resourceDragActive = ref(false)
const floatingDropTargetId = ref(null)
const floatingDropTargetStyle = ref({})
const supportedToolKeys = new Set([
  "documents",
  "tests",
  "hotpotatoes",
  "links",
  "assignments",
  "forums",
  "sections",
  "surveys",
  "toolbox",
  "certificate",
])
const requestedTool = String(route.query.lpTool || "")
const activeTool = ref(supportedToolKeys.has(requestedTool) ? requestedTool : "documents")
const activeDocumentTab = ref("files")
const activeDocumentAction = ref("list")
const prerequisiteAction = ref("")
const panelMode = ref("")
const formSubmitted = ref(false)
const sectionForm = reactive({ title: "", parentId: 0 })

const lpId = computed(() => Number(route.params.lpId || 0))
const nodeId = computed(() => Number(route.params.node || 0))
const context = computed(() => ({
  cid: Number(route.query.cid || 0),
  sid: Number(route.query.sid || 0),
  gid: Number(route.query.gid || 0),
}))

const canManage = computed(() => Boolean(builder.value?.canManageStructure))
const resources = computed(() => builder.value?.resources || {})
const addableExercises = computed(() => (resources.value.tests?.items || []).filter((resource) => resource.canAdd))
const selectedExercises = computed(() =>
  addableExercises.value.filter((resource) => selectedExerciseIds.value.includes(Number(resource.id))),
)
const allExercisesSelected = computed(
  () => addableExercises.value.length > 0 && selectedExercises.value.length === addableExercises.value.length,
)
const selectedItem = computed(() => findItem(tree.value, selectedId.value))
const selectedSectionTarget = computed(() => findItem(tree.value, selectedSectionTargetId.value))
const selectedSectionId = computed(() => {
  if (selectedItem.value?.isSection) {
    return Number(selectedItem.value.id)
  }

  return selectedSectionTarget.value?.isSection ? Number(selectedSectionTarget.value.id) : null
})
const selectedTargetLabel = computed(() => {
  const target = selectedItem.value || selectedSectionTarget.value

  return target ? target.displayTitle || target.title : builder.value?.title
})
const sectionParentOptions = computed(() => buildParentOptions(0))
const selectedParentOptions = computed(() => buildParentOptions(selectedId.value))
const documentFolderOptions = computed(() => {
  const options = []
  const rootNodeId = Number(builder.value?.documentsRootNodeId || 0)

  if (rootNodeId > 0) {
    options.push({ label: t("Documents"), value: rootNodeId })
  }

  function appendFolders(items, depth = 0) {
    ;(items || []).forEach((item) => {
      if (!item?.isFolder || Number(item.resourceNodeId || 0) <= 0) {
        return
      }

      options.push({
        label: `${"— ".repeat(depth + 1)}${item.title}`,
        value: Number(item.resourceNodeId),
      })
      appendFolders(item.children || [], depth + 1)
    })
  }

  appendFolders(resources.value.documents?.files || [])

  return options
})

const titleEditorConfig = {
  height: 120,
  menubar: false,
  toolbar: "bold italic underline subscript superscript removeformat",
}

const tools = computed(() => [
  { key: "documents", label: t("Documents"), icon: "folder-open" },
  { key: "tests", label: t("Tests"), icon: "multiple-marked" },
  { key: "hotpotatoes", label: t("Hot Potatoes"), icon: "import" },
  { key: "links", label: t("Links"), icon: "link" },
  { key: "assignments", label: t("Assignments"), icon: "inbox" },
  { key: "forums", label: t("Forums"), icon: "comment" },
  { key: "sections", label: t("Add section"), icon: "folder-multiple-plus" },
  { key: "surveys", label: t("Create survey"), icon: "form-dropdown" },
  ...(builder.value?.toolboxEnabled ? [{ key: "toolbox", label: t("Toolbox"), icon: "settings" }] : []),
  { key: "certificate", label: t("Certificate"), icon: "gradebook" },
])

const prerequisiteOptions = computed(() => [
  { label: t("Prerequisites options"), value: "" },
  { label: t("Set previous step as prerequisite for each step"), value: "set_previous" },
  { label: t("Clear all prerequisites"), value: "clear" },
])

const previewUrl = computed(() =>
  lpService.buildRuntimeUrl(lpId.value, {
    ...context.value,
    node: nodeId.value,
    gradebook: Number(route.query.gradebook || 0),
    origin: String(route.query.origin || ""),
    isStudentView: "false",
  }),
)

const learningPathQuery = computed(() => ({
  ...route.query,
  cid: context.value.cid,
  sid: context.value.sid,
  gid: context.value.gid,
  origin: "learnpath",
  lp_id: lpId.value,
  node: nodeId.value,
  type: "step",
  returnToLp: 1,
  parent: selectedSectionId.value || route.query.parent || "",
  isStudentView: "false",
  lpTool: activeTool.value,
  language: String(builder.value?.courseLanguage || ""),
}))

onMounted(async () => {
  document.addEventListener("dragstart", handleDocumentDragStart)
  document.addEventListener("dragend", handleDocumentDragEnd)
  document.addEventListener("drop", handleDocumentDragEnd)
  window.addEventListener("resize", updateFloatingDropTargetPosition)
  window.addEventListener("scroll", updateFloatingDropTargetPosition, true)

  await loadBuilder()

  if ("author-price" === String(route.query.panel || "") && builder.value?.bulkAuthorPrice?.enabled) {
    selectedId.value = 0
    panelMode.value = "author-price"
    return
  }

  const requestedItemId = Number(route.query.item_id || route.query.id || 0)
  const requestedItem = requestedItemId > 0 ? findItem(tree.value, requestedItemId) : null
  if (requestedItem) {
    selectedId.value = requestedItemId
    const requestedPanel = String(route.query.panel || "")
    if ("edit" === requestedPanel) {
      panelMode.value = "edit"
    } else if ("prerequisite" === requestedPanel && !requestedItem.isSection) {
      panelMode.value = "prerequisite"
    } else if ("audio" === requestedPanel && !requestedItem.isSection && !requestedItem.isFinal) {
      panelMode.value = "audio"
    }
    return
  }

  const parentId = Number(route.query.parent || 0)
  const parent = parentId > 0 ? findItem(tree.value, parentId) : null
  if (parent?.isSection) {
    selectedId.value = parentId
  }
})

onBeforeUnmount(() => {
  document.removeEventListener("dragstart", handleDocumentDragStart)
  document.removeEventListener("dragend", handleDocumentDragEnd)
  document.removeEventListener("drop", handleDocumentDragEnd)
  window.removeEventListener("resize", updateFloatingDropTargetPosition)
  window.removeEventListener("scroll", updateFloatingDropTargetPosition, true)
})

function isExternalResourceDrag(event) {
  const types = Array.from(event.dataTransfer?.types || [])

  return types.includes(RESOURCE_MIME_TYPE)
}

function handleDocumentDragStart(event) {
  if (!canManage.value || !isExternalResourceDrag(event)) {
    return
  }

  resourceDragActive.value = true
  floatingDropTargetId.value = null
  updateFloatingDropTargetPosition()
  window.requestAnimationFrame(updateFloatingDropTargetPosition)
}

function handleDocumentDragEnd() {
  resourceDragActive.value = false
  floatingDropTargetId.value = null
  floatingDropTargetStyle.value = {}
}

function updateFloatingDropTargetPosition() {
  if (!resourceDragActive.value || !tocColumn.value || "undefined" === typeof window) {
    return
  }

  const rect = tocColumn.value.getBoundingClientRect()
  if (rect.width <= 0) {
    return
  }

  const viewportPadding = 16
  const left = Math.max(viewportPadding, rect.left)
  const availableWidth = Math.max(0, window.innerWidth - left - viewportPadding)
  const width = Math.min(Math.max(rect.width, 240), availableWidth)
  const top = Math.max(FLOATING_DROP_TOP_OFFSET, rect.top)
  const maxHeight = Math.max(160, window.innerHeight - top - viewportPadding)

  floatingDropTargetStyle.value = {
    top: `${top}px`,
    left: `${left}px`,
    width: `${width}px`,
    maxHeight: `${maxHeight}px`,
  }
}

function handleFloatingDragOver(event, parentId) {
  if (!resourceDragActive.value || !isExternalResourceDrag(event)) {
    return
  }

  event.preventDefault()
  event.stopPropagation()
  floatingDropTargetId.value = Number(parentId || 0)

  if (event.dataTransfer) {
    event.dataTransfer.dropEffect = "copy"
  }
}

function handleFloatingDragLeave(event, parentId) {
  if (event.currentTarget.contains(event.relatedTarget)) {
    return
  }

  if (floatingDropTargetId.value === Number(parentId || 0)) {
    floatingDropTargetId.value = null
  }
}

function handleFloatingResourceDrop(event, parentId) {
  if (!isExternalResourceDrag(event)) {
    handleDocumentDragEnd()
    return
  }

  event.preventDefault()
  event.stopPropagation()

  const raw = event.dataTransfer?.getData(RESOURCE_MIME_TYPE)
  handleDocumentDragEnd()
  if (!raw) {
    return
  }

  try {
    handleResourceDrop({
      resource: JSON.parse(raw),
      parentId: Number(parentId || 0) || null,
    })
  } catch {
    // Ignore data that does not come from the learning path resource selector.
  }
}

async function loadBuilder(showLoading = true) {
  if (showLoading) {
    loading.value = true
  }

  try {
    builder.value = await lpService.getBuilder(lpId.value, context.value)
    if (activeTool.value === "toolbox" && !builder.value?.toolboxEnabled) {
      activeTool.value = "documents"
    }
    tree.value = cloneItems(builder.value.items || [])
    const availableExerciseIds = new Set(addableExercises.value.map((resource) => Number(resource.id)))
    selectedExerciseIds.value = selectedExerciseIds.value.filter((id) => availableExerciseIds.has(id))
    if (selectedId.value && !findItem(tree.value, selectedId.value)) {
      selectedId.value = 0
    }
    if (selectedSectionTargetId.value && !findItem(tree.value, selectedSectionTargetId.value)) {
      selectedSectionTargetId.value = 0
    }
  } catch (error) {
    showErrorNotification(error)
  } finally {
    if (showLoading) {
      loading.value = false
    }
  }
}

function cloneItems(items) {
  return items.map((item) => ({ ...item, children: cloneItems(item.children || []) }))
}

function findItem(items, id) {
  for (const item of items) {
    if (item.id === id) {
      return item
    }
    const child = findItem(item.children || [], id)
    if (child) {
      return child
    }
  }

  return null
}

function selectItem(id) {
  selectedId.value = id

  const item = findItem(tree.value, id)
  selectedSectionTargetId.value = item?.isSection ? Number(item.id) : 0
  panelMode.value = ""
  if ("audio" === String(route.query.panel || "") && item && !item.isSection && !item.isFinal) {
    panelMode.value = "audio"
  }
}

function openItemEditor(id) {
  const item = findItem(tree.value, id)
  if (!item) {
    return
  }

  if (item.itemType === "quiz" && Number(item.resourceId || 0) > 0) {
    router.push({
      name: "ExerciseEdit",
      params: { node: nodeId.value, exerciseId: Number(item.resourceId) },
      query: {
        ...learningPathQuery.value,
        lp_item_id: Number(item.id || 0) || undefined,
        lpTool: "tests",
      },
    })
    return
  }

  selectedId.value = id
  panelMode.value = "edit"
}

function openItemPrerequisite(id) {
  const item = findItem(tree.value, id)
  if (!item || item.isSection) {
    return
  }

  selectedId.value = id
  panelMode.value = "prerequisite"
}

function openItemAudio(id) {
  const item = findItem(tree.value, id)
  if (!item || item.isSection || item.isFinal) {
    return
  }

  selectedId.value = id
  panelMode.value = "audio"
}

function openBulkAuthorPrice() {
  if (!builder.value?.bulkAuthorPrice?.enabled) {
    return
  }

  selectedId.value = 0
  panelMode.value = "author-price"
}

function buildParentOptions(excludedItemId) {
  const excludedIds = new Set()
  const currentItem = excludedItemId ? findItem(tree.value, excludedItemId) : null

  function excludeBranch(item) {
    excludedIds.add(item.id)
    ;(item.children || []).forEach(excludeBranch)
  }

  if (currentItem) {
    excludeBranch(currentItem)
  }

  const options = [{ label: builder.value?.title || t("Learning path"), value: 0 }]

  function appendSections(items, depth = 0) {
    items.forEach((item) => {
      if (!item.isSection || excludedIds.has(item.id)) {
        return
      }

      options.push({
        label: `${"— ".repeat(depth + 1)}${item.displayTitle || item.title}`,
        value: item.id,
      })
      appendSections(item.children || [], depth + 1)
    })
  }

  appendSections(tree.value)

  return options
}

async function createSection() {
  formSubmitted.value = true
  if (
    !String(sectionForm.title || "")
      .replace(/<[^>]*>/g, "")
      .trim()
  ) {
    showErrorNotification(t("Title is required"))
    return
  }

  saving.value = true
  try {
    const created = await lpService.createBuilderSection(lpId.value, context.value, {
      title: sectionForm.title,
      parentId: sectionForm.parentId,
    })
    sectionForm.title = ""
    selectedId.value = Number(created.id || 0)
    showSuccessNotification(t("Added"))
    await loadBuilder()
  } catch (error) {
    showErrorNotification(error)
  } finally {
    saving.value = false
  }
}

async function toggleManualValidation(item) {
  if (!item || addingResourceKey.value) {
    return
  }

  try {
    await lpService.updateBuilderItemManualValidation(
      lpId.value,
      item.id,
      context.value,
      "manual_validation" !== item.itemType,
    )
    showSuccessNotification(t("Updated"))
    await loadBuilder(false)
  } catch (error) {
    showErrorNotification(error)
  }
}

function confirmDeleteItem(id) {
  if (addingResourceKey.value) {
    return
  }

  const item = findItem(tree.value, id)
  if (!item) {
    return
  }

  requireConfirmation({
    message: t("Are you sure you want to delete this item?"),
    accept: async () => {
      try {
        await lpService.deleteBuilderItem(lpId.value, id, context.value)
        if (selectedId.value === id) {
          selectedId.value = 0
          panelMode.value = ""
        }
        showSuccessNotification(t("Deleted"))
        await loadBuilder()
      } catch (error) {
        showErrorNotification(error)
      }
    },
  })
}

async function addResource(resource, parentId = selectedSectionId.value, exportAllowed = false) {
  if (!resource?.canAdd || !canManage.value || addingResourceKey.value || savingOrder.value) {
    return
  }

  const key = `${resource.resourceType}-${resource.id}`
  exerciseAddProgress.value = null
  addingResourceKey.value = key
  try {
    const created = await lpService.addBuilderResource(lpId.value, context.value, {
      resourceType: resource.resourceType,
      resourceId: Number(resource.id),
      ...(resource.resourceType === "hotpotatoes" ? { entrypoint: resource.entrypoint } : {}),
      parentId: parentId || null,
      exportAllowed: Boolean(exportAllowed),
    })
    selectedId.value = Number(created.id || 0)
    if (resource.resourceType === "quiz") {
      selectedExerciseIds.value = selectedExerciseIds.value.filter((id) => id !== Number(resource.id))
    }
    showSuccessNotification(t("Added"))
    await loadBuilder(false)
  } catch (error) {
    showErrorNotification(error)
  } finally {
    addingResourceKey.value = ""
  }
}

async function addResources(resourceItems, parentId = selectedSectionId.value, exportAllowed = false, onAdded = null) {
  const validResources = (resourceItems || []).filter((resource) => resource?.canAdd)
  if (validResources.length === 0 || !canManage.value || addingResourceKey.value || savingOrder.value) {
    return false
  }

  addingResourceKey.value = "upload"
  const targetLpId = lpId.value
  const targetContext = { ...context.value }

  try {
    let lastCreatedId = 0

    for (const resource of validResources) {
      const created = await lpService.addBuilderResource(targetLpId, targetContext, {
        resourceType: resource.resourceType,
        resourceId: Number(resource.id),
        ...(resource.resourceType === "hotpotatoes" ? { entrypoint: resource.entrypoint } : {}),
        parentId: parentId || null,
        exportAllowed: Boolean(exportAllowed),
      })
      lastCreatedId = Number(created.id || lastCreatedId)
      onAdded?.()
    }

    selectedId.value = lastCreatedId
    showSuccessNotification(t("Added"))
    await loadBuilder(false)

    return true
  } catch (error) {
    // A request may have reached the server even if its response was lost.
    await loadBuilder(false)
    showErrorNotification(error)

    return false
  } finally {
    addingResourceKey.value = ""
  }
}

async function handleItemSaved(itemId) {
  selectedId.value = Number(itemId || selectedId.value)
  panelMode.value = ""
  await loadBuilder(false)
}

async function handleQuickTestCreated(result) {
  selectedId.value = Number(result?.itemId || 0)
  activeTool.value = "tests"
  panelMode.value = ""
  await loadBuilder(false)
}

async function handlePrerequisiteSaved(itemId) {
  selectedId.value = Number(itemId || selectedId.value)
  panelMode.value = ""
  await loadBuilder(false)
}

async function handleAudioSaved(itemId) {
  selectedId.value = Number(itemId || selectedId.value)
  panelMode.value = "audio"
  await loadBuilder(false)
}

async function handleBulkAuthorPriceSaved() {
  panelMode.value = "author-price"
  await loadBuilder(false)
}

function handleResourceDrop({ resource, parentId }) {
  addResource(resource, parentId)
}

async function onStructureChanged() {
  if (!canManage.value || savingOrder.value || addingResourceKey.value) {
    return
  }

  moveFinalItemToEnd()
  savingOrder.value = true
  try {
    await lpService.reorderBuilderItems(lpId.value, context.value, {
      order: flattenTree(tree.value),
    })
    showSuccessNotification(t("Updated"))
  } catch (error) {
    showErrorNotification(error)
    await loadBuilder()
  } finally {
    savingOrder.value = false
  }
}

function flattenTree(items, parentId = null, result = []) {
  items.forEach((item) => {
    result.push({ id: item.id, parentId })
    flattenTree(item.children || [], item.id, result)
  })

  return result
}

function moveFinalItemToEnd() {
  const index = tree.value.findIndex((item) => item.isFinal)
  if (index < 0 || index === tree.value.length - 1) {
    return
  }
  const [finalItem] = tree.value.splice(index, 1)
  finalItem.children = []
  tree.value.push(finalItem)
}

async function applyPrerequisiteAction() {
  const action = prerequisiteAction.value
  if (!action) {
    return
  }

  try {
    await lpService.updateBuilderPrerequisites(lpId.value, context.value, {
      action,
    })
    showSuccessNotification(t("Updated"))
    await loadBuilder()
  } catch (error) {
    showErrorNotification(error)
  } finally {
    prerequisiteAction.value = ""
  }
}

function openRoute(name, params = {}, query = {}) {
  return router.push({
    name,
    params: { node: nodeId.value, ...params },
    query: { ...learningPathQuery.value, ...query },
  })
}

function openCreateForum() {
  return openRoute("ForumList", {}, { action: "add", create: "forum" })
}

function openCreateAssignment() {
  return openRoute("AssignmentsCreate")
}

function selectTool(toolKey) {
  if (addingResourceKey.value || !supportedToolKeys.has(toolKey)) {
    return
  }

  if (selectedItem.value?.isSection) {
    selectedSectionTargetId.value = Number(selectedItem.value.id)
  }
  selectedId.value = 0
  if (toolKey !== activeTool.value) {
    selectedExerciseIds.value = []
    exerciseAddProgress.value = null
  }
  activeTool.value = toolKey
  panelMode.value = ""
  if ("documents" === toolKey) {
    activeDocumentAction.value = "list"
  }

  router.replace({
    name: route.name,
    params: route.params,
    query: { ...route.query, lpTool: toolKey },
  })
}

function selectDocumentList(tab) {
  panelMode.value = ""
  activeDocumentTab.value = tab
  activeDocumentAction.value = "list"
}

function resetBuilderSelection() {
  selectedId.value = 0
  selectedSectionTargetId.value = 0
  panelMode.value = ""
}

function selectDocumentAction(action) {
  panelMode.value = ""
  activeDocumentAction.value = action
}

function selectAllExercises(checked) {
  selectedExerciseIds.value = checked ? addableExercises.value.map((resource) => Number(resource.id)) : []
}

async function addSelectedExercises() {
  if (!canManage.value || addingResourceKey.value || savingOrder.value || !selectedExercises.value.length) {
    return
  }

  // Preserve the displayed resource order and the selected section throughout the operation.
  const items = [...selectedExercises.value]
  const parentId = selectedSectionId.value
  exerciseAddProgress.value = { added: 0, total: items.length }
  await addResources(items, parentId, false, () => {
    exerciseAddProgress.value.added += 1
  })
  // Do not retry a failed request automatically: inspect the refreshed tree first.
  selectedExerciseIds.value = []
}

async function handleInlineDocumentCreated({ resource, parentId, exportAllowed }) {
  await addResource(resource, parentId, exportAllowed)
  activeDocumentAction.value = "list"
}

async function handleInlineDocumentUploaded({ resources: uploadedResources, parentId, exportAllowed }) {
  const wasAdded = await addResources(uploadedResources, parentId, exportAllowed)
  if (wasAdded) {
    activeDocumentAction.value = "list"
  }
}

async function handleCertificateSaved(result) {
  selectedId.value = Number(result?.itemId || 0)
  panelMode.value = ""
  await loadBuilder()
}

function goBack() {
  router.push({ name: "LpList", query: route.query })
}
</script>

<template>
  <div class="space-y-4">
    <SectionHeader
      :show-student-view-button="false"
      :title="t('Edit learnpath')"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
        @click="goBack"
      />
      <BaseButton
        :label="t('Preview')"
        :to-url="previewUrl"
        icon="preview"
        only-icon
        type="primary-text"
      />
      <BaseButton
        :label="t('Settings')"
        :route="{ name: 'LpSettings', params: { lpId }, query: route.query }"
        icon="settings"
        only-icon
        type="secondary-text"
      />
      <BaseButton
        v-if="builder?.bulkAuthorPrice?.enabled"
        :label="t('Author')"
        icon="join-group"
        only-icon
        type="secondary-text"
        @click="openBulkAuthorPrice"
      />

      <BaseSelect
        id="lp-builder-prerequisite-options"
        v-model="prerequisiteAction"
        class="!mb-0 w-full sm:w-80"
        :disabled="!canManage"
        :label="t('Prerequisites options')"
        :options="prerequisiteOptions"
        name="prerequisiteAction"
        option-label="label"
        option-value="value"
        @change="applyPrerequisiteAction"
      />
    </SectionHeader>

    <div
      v-if="loading"
      class="rounded-xl border border-gray-20 bg-white p-6 text-center text-gray-90"
    >
      {{ t("Loading") }}...
    </div>

    <div
      v-else
      class="grid gap-4 xl:grid-cols-[minmax(320px,34%)_minmax(0,1fr)]"
    >
      <div
        ref="tocColumn"
        class="self-stretch"
      >
        <div class="xl:sticky xl:top-4 xl:z-10">
          <BaseCard>
            <template #header>
              <button
                class="w-full border-s-4 border-secondary px-3 py-2 text-start text-body-1 font-semibold text-gray-90"
                type="button"
                @click="resetBuilderSelection"
              >
                {{ builder?.title || t("Learning path") }}
              </button>
            </template>

            <div class="p-3">
              <LpBuilderTree
                v-model:items="tree"
                :can-manage="canManage && !savingOrder && !addingResourceKey"
                :parent-id="0"
                :selected-id="selectedId"
                @delete="confirmDeleteItem"
                @edit="openItemEditor"
                @manual-validation="toggleManualValidation(findItem(tree, $event))"
                @prerequisite="openItemPrerequisite"
                @resource-drop="handleResourceDrop"
                @select="selectItem"
                @structure-changed="onStructureChanged"
              />
              <div
                v-if="savingOrder"
                class="pt-2 text-center text-caption text-gray-90"
              >
                {{ t("Loading") }}...
              </div>
            </div>
          </BaseCard>
        </div>
      </div>

      <div class="min-w-0 space-y-3">
        <BaseCard>
          <div class="flex flex-wrap items-center justify-start gap-2 p-3">
            <BaseButton
              v-for="tool in tools"
              :key="tool.key"
              :disabled="Boolean(addingResourceKey)"
              :label="tool.label"
              :icon="tool.icon"
              class="lp-builder-tool-button !h-20 !w-20"
              only-icon
              :type="activeTool === tool.key ? 'primary' : 'primary-text'"
              @click="selectTool(tool.key)"
            />
          </div>
        </BaseCard>

        <BaseCard>
          <div class="space-y-4 p-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <div
                class="font-semibold"
                :class="selectedItem ? 'text-body-1 text-gray-90' : 'text-body-2 text-gray-90'"
              >
                {{ selectedTargetLabel || t("Learning path") }}
              </div>

              <div
                v-if="selectedItem && canManage && !addingResourceKey"
                class="flex items-center gap-1"
              >
                <BaseButton
                  :label="t('Edit')"
                  icon="edit"
                  only-icon
                  size="small"
                  type="secondary-text"
                  @click="openItemEditor(selectedItem.id)"
                />
                <BaseButton
                  v-if="!selectedItem.isSection"
                  :label="t('Prerequisites')"
                  icon="graph"
                  only-icon
                  size="small"
                  type="primary-text"
                  @click="openItemPrerequisite(selectedItem.id)"
                />
                <BaseButton
                  v-if="['document', 'manual_validation'].includes(selectedItem.itemType)"
                  :label="
                    'manual_validation' === selectedItem.itemType
                      ? t('Turn into a standard document')
                      : t('Turn into a manual validation item')
                  "
                  icon="account-check"
                  only-icon
                  size="small"
                  type="secondary-text"
                  @click="toggleManualValidation(selectedItem)"
                />
                <BaseButton
                  v-if="!selectedItem.isSection && !selectedItem.isFinal"
                  :label="t('Add audio')"
                  icon="record-add"
                  only-icon
                  size="small"
                  type="primary-text"
                  @click="openItemAudio(selectedItem.id)"
                />
                <BaseButton
                  :label="t('Delete')"
                  icon="delete"
                  only-icon
                  size="small"
                  type="danger-text"
                  @click="confirmDeleteItem(selectedItem.id)"
                />
              </div>
            </div>

            <LpCertificateForm
              v-if="panelMode === 'edit' && selectedItem?.isFinal"
              :certificate="builder?.certificate || {}"
              :context="context"
              :documents-root-node-id="
                Number(builder?.defaultDocumentParentNodeId || builder?.documentsRootNodeId || 0)
              "
              :lp-id="lpId"
              @saved="handleCertificateSaved"
            />

            <LpBuilderItemForm
              v-else-if="panelMode === 'edit' && selectedItem"
              :ai-quick-test-enabled="Boolean(builder?.aiQuickTestEnabled)"
              :ai-quick-test-providers="builder?.aiQuickTestProviders || []"
              :context="context"
              :item="selectedItem"
              :lp-id="lpId"
              :parent-options="selectedParentOptions"
              :title-as-html="Boolean(builder?.titleAsHtml)"
              @quick-test-created="handleQuickTestCreated"
              @saved="handleItemSaved"
            />

            <LpBuilderPrerequisiteForm
              v-else-if="panelMode === 'prerequisite' && selectedItem"
              :context="context"
              :item="selectedItem"
              :items="tree"
              :lp-id="lpId"
              @saved="handlePrerequisiteSaved"
            />

            <LpItemAudioForm
              v-else-if="panelMode === 'audio' && selectedItem"
              :audio-items="resources.audio?.items || []"
              :context="context"
              :documents-root-node-id="
                Number(builder?.defaultDocumentParentNodeId || builder?.documentsRootNodeId || 0)
              "
              :item="selectedItem"
              :lp-id="lpId"
              @saved="handleAudioSaved"
            />

            <LpBulkAuthorPriceForm
              v-else-if="panelMode === 'author-price' && builder?.bulkAuthorPrice?.enabled"
              :configuration="builder.bulkAuthorPrice"
              :context="context"
              :items="tree"
              :lp-id="lpId"
              @saved="handleBulkAuthorPriceSaved"
            />

            <div v-else-if="selectedItem" />

            <template v-else-if="activeTool === 'documents'">
              <div class="flex flex-wrap gap-2 border-b border-gray-20 pb-3">
                <BaseButton
                  :label="t('Files')"
                  :type="
                    activeDocumentAction === 'list' && activeDocumentTab === 'files'
                      ? 'primary'
                      : 'tertiary-alternative'
                  "
                  @click="selectDocumentList('files')"
                />
                <BaseButton
                  :label="t('Videos')"
                  :type="
                    activeDocumentAction === 'list' && activeDocumentTab === 'videos'
                      ? 'primary'
                      : 'tertiary-alternative'
                  "
                  @click="selectDocumentList('videos')"
                />
                <BaseButton
                  :label="t('Create a new document')"
                  icon="file-add"
                  :type="activeDocumentAction === 'create' ? 'primary' : 'success-text'"
                  @click="selectDocumentAction('create')"
                />
                <BaseButton
                  :label="t('Upload')"
                  icon="file-upload"
                  :type="activeDocumentAction === 'upload' ? 'primary' : 'success-text'"
                  @click="selectDocumentAction('upload')"
                />
              </div>

              <template v-if="activeDocumentAction === 'list'">
                <LpBuilderResourceList
                  v-if="activeDocumentTab === 'files'"
                  :can-manage="canManage"
                  :items="resources.documents?.files || []"
                  @add="addResource"
                />
                <LpBuilderResourceList
                  v-else
                  :can-manage="canManage"
                  :items="resources.documents?.videos || []"
                  @add="addResource"
                />
              </template>

              <LpInlineDocumentForm
                v-else-if="activeDocumentAction === 'create'"
                :context="context"
                :default-document-parent-id="
                  Number(builder?.defaultDocumentParentNodeId || builder?.documentsRootNodeId || 0)
                "
                :default-lp-parent-id="selectedSectionId ?? 0"
                :document-folder-options="documentFolderOptions"
                :lp-parent-options="sectionParentOptions"
                :search-enabled="Boolean(builder?.searchEnabled)"
                @created="handleInlineDocumentCreated"
              />

              <LpInlineDocumentUpload
                v-else
                :context="context"
                :default-document-parent-id="
                  Number(builder?.defaultDocumentParentNodeId || builder?.documentsRootNodeId || 0)
                "
                :document-folder-options="documentFolderOptions"
                :file-kind="activeDocumentTab"
                :lp-parent-id="selectedSectionId"
                :search-enabled="Boolean(builder?.searchEnabled)"
                @uploaded="handleInlineDocumentUploaded"
              />
            </template>

            <template v-else-if="activeTool === 'tests'">
              <div class="flex flex-wrap items-center justify-end gap-2">
                <BaseButton
                  :disabled="!canManage || Boolean(addingResourceKey)"
                  :label="t('New test')"
                  icon="multiple-marked"
                  type="success"
                  @click="openRoute('ExerciseCreate', {}, { lpTool: 'tests' })"
                />
              </div>
              <div
                v-if="canManage && addableExercises.length"
                class="flex flex-wrap items-center gap-2"
              >
                <BaseCheckbox
                  id="lp-builder-select-all-exercises"
                  :model-value="allExercisesSelected"
                  :disabled="Boolean(addingResourceKey) || savingOrder"
                  :indeterminate="selectedExercises.length > 0 && !allExercisesSelected"
                  :label="t('Select all')"
                  name="selectAllExercises"
                  @update:model-value="selectAllExercises"
                />
                <BaseButton
                  :disabled="selectedExercises.length === 0 || Boolean(addingResourceKey) || savingOrder"
                  :is-loading="Boolean(addingResourceKey) && exerciseAddProgress !== null"
                  :label="t('Add')"
                  icon="plus"
                  type="primary"
                  @click="addSelectedExercises"
                />
                <span class="text-sm text-gray-90">{{ t("Selected") }}: {{ selectedExercises.length }}</span>
              </div>
              <p
                v-if="exerciseAddProgress"
                aria-live="polite"
                class="text-sm text-gray-90"
              >
                {{ t("Added") }}: {{ exerciseAddProgress.added }} / {{ exerciseAddProgress.total }}
              </p>
              <LpBuilderResourceList
                v-model:selected-ids="selectedExerciseIds"
                :can-manage="canManage && !addingResourceKey && !savingOrder"
                :items="resources.tests?.items || []"
                :selectable="canManage"
                @add="addResource"
              />
            </template>

            <template v-else-if="activeTool === 'hotpotatoes'">
              <div class="flex justify-end">
                <BaseButton
                  :label="t('Import Hot Potatoes')"
                  icon="import"
                  type="success"
                  @click="openRoute('HotPotatoesList', {}, { lpTool: 'hotpotatoes' })"
                />
              </div>
              <LpBuilderResourceList
                :can-manage="canManage"
                :items="resources.hotpotatoes?.items || []"
                @add="addResource"
              />
            </template>

            <template v-else-if="activeTool === 'links'">
              <div class="flex justify-end">
                <BaseButton
                  :label="t('Add a link')"
                  icon="link-add"
                  type="success"
                  @click="openRoute('CreateLink')"
                />
              </div>
              <LpBuilderResourceList
                :can-manage="canManage"
                :items="resources.links?.items || []"
                @add="addResource"
              />
            </template>

            <template v-else-if="activeTool === 'assignments'">
              <div class="flex justify-end">
                <BaseButton
                  :label="t('Create assignment')"
                  icon="plus"
                  type="success"
                  @click="openCreateAssignment"
                />
              </div>
              <LpBuilderResourceList
                :can-manage="canManage"
                :items="resources.assignments?.items || []"
                @add="addResource"
              />
            </template>

            <template v-else-if="activeTool === 'forums'">
              <div class="flex justify-end">
                <BaseButton
                  :label="t('Create a new forum')"
                  icon="plus"
                  type="success"
                  @click="openCreateForum"
                />
              </div>
              <div
                v-if="resources.forums?.items?.length"
                class="space-y-3"
              >
                <div
                  v-for="forum in resources.forums.items"
                  :key="forum.id"
                  class="rounded-lg border border-gray-20"
                >
                  <div class="p-2">
                    <LpBuilderResourceList
                      :can-manage="canManage"
                      :items="[forum]"
                      @add="addResource"
                    />
                  </div>
                  <div
                    v-if="forum.threads?.length"
                    class="border-t border-gray-20 bg-gray-10 p-2 ps-6"
                  >
                    <LpBuilderResourceList
                      :can-manage="canManage"
                      :items="forum.threads"
                      @add="addResource"
                    />
                  </div>
                </div>
              </div>
              <div
                v-else
                class="rounded-lg border border-dashed border-gray-25 p-6 text-center text-gray-90"
              >
                {{ t("No data available") }}
              </div>
            </template>

            <template v-else-if="activeTool === 'sections'">
              <div class="grid gap-4 lg:grid-cols-2">
                <BaseTinyEditor
                  v-if="builder?.titleAsHtml"
                  editor-id="lp-builder-new-section-title"
                  v-model="sectionForm.title"
                  :editor-config="titleEditorConfig"
                  :title="t('Title')"
                  required
                />
                <BaseInputText
                  v-else
                  id="lp-builder-new-section-title"
                  v-model="sectionForm.title"
                  :error-text="t('This field cannot be empty')"
                  :form-submitted="formSubmitted"
                  :is-invalid="formSubmitted && !String(sectionForm.title || '').trim()"
                  :label="t('Title')"
                  name="sectionTitle"
                  required
                />
                <BaseSelect
                  id="lp-builder-new-section-parent"
                  v-model="sectionForm.parentId"
                  :label="t('Parent')"
                  :options="sectionParentOptions"
                  name="sectionParentId"
                  option-label="label"
                  option-value="value"
                />
              </div>
              <div class="flex justify-end">
                <BaseButton
                  :is-loading="saving"
                  :label="t('Add section')"
                  icon="save"
                  type="success"
                  @click="createSection"
                />
              </div>
            </template>

            <template v-else-if="activeTool === 'surveys'">
              <div class="flex justify-end">
                <BaseButton
                  :label="t('Create survey')"
                  icon="plus"
                  type="success"
                  @click="openRoute('SurveyCreate')"
                />
              </div>
              <LpBuilderResourceList
                :can-manage="canManage"
                :items="resources.surveys?.items || []"
                @add="addResource"
              />
            </template>

            <template v-else-if="activeTool === 'toolbox'">
              <LpBuilderResourceList
                :can-manage="canManage"
                :items="resources.toolbox?.items || []"
                @add="addResource"
              />
            </template>

            <LpCertificateForm
              v-else-if="activeTool === 'certificate'"
              :certificate="builder?.certificate || {}"
              :context="context"
              :documents-root-node-id="Number(builder?.documentsRootNodeId || 0)"
              :lp-id="lpId"
              @saved="handleCertificateSaved"
            />
          </div>
        </BaseCard>
      </div>
    </div>

    <Teleport to="body">
      <div
        v-if="resourceDragActive && canManage"
        class="pointer-events-none fixed inset-0 z-[1100]"
      >
        <div
          class="pointer-events-auto fixed overflow-y-auto rounded-xl border border-gray-20 bg-white p-3 shadow-2xl"
          :style="floatingDropTargetStyle"
        >
          <div class="mb-3 border-s-4 border-secondary px-3 py-2 text-body-1 font-semibold text-gray-90">
            {{ builder?.title || t("Learning path") }}
          </div>

          <div class="space-y-2">
            <div
              v-for="option in sectionParentOptions"
              :key="`floating-lp-drop-${option.value}`"
              class="flex min-h-14 items-center justify-center rounded-lg border border-dashed px-3 py-3 text-center text-body-2 transition"
              :class="
                floatingDropTargetId === Number(option.value || 0)
                  ? 'border-primary bg-primary-light text-gray-90 ring-2 ring-primary-border'
                  : 'border-support-3 bg-support-1 text-support-5'
              "
              @dragenter="handleFloatingDragOver($event, option.value)"
              @dragleave="handleFloatingDragLeave($event, option.value)"
              @dragover="handleFloatingDragOver($event, option.value)"
              @drop="handleFloatingResourceDrop($event, option.value)"
            >
              {{ Number(option.value || 0) === 0 ? t("Drag and drop an element here") : option.label }}
            </div>
          </div>
        </div>
      </div>
    </Teleport>
  </div>
</template>
<style scoped>
:deep(.lp-builder-tool-button .p-button-icon) {
  font-size: 3rem;
  line-height: 1;
}
</style>
