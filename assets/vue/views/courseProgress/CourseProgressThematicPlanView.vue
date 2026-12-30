<template>
  <section class="space-y-6">
    <SectionHeader :title="t('Thematic plan')" />

    <div
      v-if="isLoading"
      class="py-6 text-center text-gray-90"
      role="status"
    >
      {{ t("Loading...") }}
    </div>

    <BaseMessage
      v-else-if="loadErrorMessage"
      type="danger"
    >
      {{ loadErrorMessage }}
    </BaseMessage>

    <form
      v-else
      class="space-y-6"
      novalidate
      @submit.prevent="savePlans(false)"
    >
      <div class="space-y-3">
        <div
          class="break-words text-xl font-bold text-gray-90"
          dir="auto"
          v-html="thematicTitle"
        ></div>
        <div
          v-if="thematicContent"
          class="prose max-w-none break-words text-gray-90"
          dir="auto"
          v-html="thematicContent"
        ></div>
      </div>

      <div class="space-y-4">
        <section
          v-for="(item, index) in items"
          :key="item.descriptionType"
        >
          <SectionHeader
            :show-student-view-button="false"
            :title="item.isCustom ? t('Other') : t(item.defaultTitle || item.title)"
            size="3"
          >
            <BaseButton
              :label="t('Delete')"
              icon="delete"
              only-icon
              size="small"
              type="danger-text"
              @click="clearOrRemoveItem(item, index)"
            />
          </SectionHeader>

          <div class="space-y-4">
            <BaseMessage
              v-if="item.help"
              type="info"
            >
              {{ t(item.help) }}
            </BaseMessage>

            <BaseInputText
              :id="`course_progress_plan_title_${item.descriptionType}`"
              v-model="item.title"
              :label="t('Title')"
              :name="`title[${item.descriptionType}]`"
            />

            <BaseTinyEditor
              v-model="item.description"
              :editor-id="`course_progress_plan_description_${item.descriptionType}`"
              :editor-config="editorConfig"
              :full-page="false"
              :title="t('Description')"
            />
          </div>
        </section>
      </div>

      <div class="flex flex-wrap justify-end gap-2">
        <BaseButton
          icon="close"
          :label="t('Cancel')"
          type="tertiary-alternative"
          :route="listRoute"
        />
        <BaseButton
          icon="plus"
          :disabled="isSaving"
          :is-loading="isSaving && saveMode === 'add'"
          :label="t('Save and add new item')"
          name="save_and_add"
          type="success"
          @click="savePlans(true)"
        />
        <BaseButton
          icon="save"
          :disabled="isSaving"
          :is-loading="isSaving && saveMode === 'save'"
          :label="t('Save')"
          name="save"
          type="success"
          is-submit
        />
      </div>
    </form>
  </section>
</template>

<script setup>
import { computed, onMounted, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseTinyEditor from "../../components/basecomponents/BaseTinyEditor.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import courseProgressService from "../../services/courseProgressService"
import { useStudentViewRefresh } from "../../composables/useStudentViewRefresh"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import { useNotification } from "../../composables/notification"

const { t } = useI18n()
const { showErrorNotification, showSuccessNotification } = useNotification()
const route = useRoute()
const router = useRouter()
const { requireConfirmation } = useConfirmation()

const isLoading = ref(false)
const isSaving = ref(false)
const saveMode = ref("")
const loadErrorMessage = ref("")
const thematicTitle = ref("")
const thematicContent = ref("")
const items = ref([])

const editorConfig = {
  toolbar: "bold italic underline | bullist numlist | link unlink | removeformat",
  menubar: false,
  height: 180,
}

const thematicId = computed(() => Number(route.params.thematicId || 0))

const listRoute = computed(() => ({
  name: "CourseProgressList",
  params: { node: route.params.node },
  query: getContextParams(),
}))

function getQueryValue(value) {
  return Array.isArray(value) ? value[0] : value
}

function getContextParams() {
  const params = {
    cid: getQueryValue(route.query.cid),
  }
  const sid = Number(getQueryValue(route.query.sid) || 0)
  const gid = Number(getQueryValue(route.query.gid) || 0)

  if (sid > 0) {
    params.sid = sid
  }

  if (gid > 0) {
    params.gid = gid
  }


  return params
}

function normalizeItems(responseItems) {
  return (Array.isArray(responseItems) ? responseItems : []).map((item) => ({
    iid: item.iid ?? null,
    descriptionType: Number(item.descriptionType || 0),
    title: item.usesDefaultTitle ? t(item.defaultTitle || item.title) : String(item.title || ""),
    description: String(item.description || ""),
    defaultTitle: String(item.defaultTitle || ""),
    help: String(item.help || ""),
    isCustom: Boolean(item.isCustom),
  }))
}

function applyResponse(response) {
  thematicTitle.value = response.thematicTitle || ""
  thematicContent.value = response.thematicContent || ""
  items.value = normalizeItems(response.items)
}

async function loadPlans() {
  isLoading.value = true
  loadErrorMessage.value = ""

  try {
    const response = await courseProgressService.getThematicPlans(thematicId.value, getContextParams())
    applyResponse(response)
  } catch (error) {
    console.error("Error loading thematic plans", error)
    loadErrorMessage.value =
      error?.response?.data?.detail || error?.response?.data?.["hydra:description"] || t("An error occurred")
  } finally {
    isLoading.value = false
  }
}

function clearOrRemoveItem(item, index) {
  if (!item.isCustom) {
    item.description = ""

    return
  }

  requireConfirmation({
    message: `${t("Are you sure you want to delete")} "${item.title || t("Other")}"?`,
    accept: () => items.value.splice(index, 1),
  })
}

async function savePlans(addNewItem) {
  if (isSaving.value) {
    return
  }

  isSaving.value = true
  saveMode.value = addNewItem ? "add" : "save"

  try {
    const payload = {
      thematicId: thematicId.value,
      items: items.value.map((item) => ({
        iid: item.iid,
        descriptionType: item.descriptionType,
        title: item.title,
        description: item.description,
      })),
      addNewItem,
    }

    const response = await courseProgressService.saveThematicPlans(thematicId.value, payload, getContextParams())

    if (addNewItem) {
      applyResponse(response)
      showSuccessNotification(t("Update successful"))

      return
    }

    await router.push({
      name: "CourseProgressList",
      params: { node: route.params.node },
      query: {
        ...getContextParams(),
        saved: 1,
      },
    })
  } catch (error) {
    console.error("Error saving thematic plans", error)
    showErrorNotification(
      error?.response?.data?.detail || error?.response?.data?.["hydra:description"] || t("An error occurred"),
    )
  } finally {
    isSaving.value = false
    saveMode.value = ""
  }
}

onMounted(loadPlans)

useStudentViewRefresh(loadPlans)

watch(
  () => [route.params.thematicId, route.query.cid, route.query.sid, route.query.gid],
  loadPlans,
)
</script>
