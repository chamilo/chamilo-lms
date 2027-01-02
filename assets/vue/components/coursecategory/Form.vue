<template>
  <div class="flex flex-col gap-8">
    <SectionHeader
      :title="t(categoryId ? 'Edit this category' : 'Add category')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        only-icon
        size="small"
        type="tertiary-alternative-text"
        :route="backRoute"
      />
    </SectionHeader>
    <Message
      v-if="error"
      severity="error"
      :closable="false"
      >{{ error }}</Message
    >
    <p
      v-if="loading"
      role="status"
    >
      {{ t("Loading...") }}
    </p>
    <form
      v-if="data"
      class="flex flex-col gap-8"
      @submit.prevent="submit"
    >
      <Fieldset :legend="t('Category')">
        <div class="flex flex-col gap-4">
          <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
            <BaseInputText
              id="code"
              v-model="form.code"
              name="code"
              :label="t('Category code')"
              required
              show-required-marker
              maxlength="40"
            />
            <BaseInputText
              v-if="!data.htmlTitle"
              id="title"
              v-model="form.title"
              name="title"
              :label="t('Category name')"
              required
              show-required-marker
            />
            <BaseTinyEditor
              v-else
              v-model="form.title"
              editor-id="title"
              :enable-image-map="false"
              :title="t('Category name')"
              show-required-marker
              compact-toolbar
              :full-page="false"
            />
            <BaseSelect
              id="parent_id"
              v-model="form.parentId"
              name="parent_id"
              :label="t('Parent category')"
              :options="[{ value: 0, label: t('No parent category') }, ...data.parents]"
              :disabled="!categoryId && !!initialParent"
              filter
            />
            <BaseRadioButtons
              v-model="form.authCourseChild"
              name="auth_course_child"
              :title="t('Allow adding courses in this category?')"
              :options="[
                { value: 'TRUE', label: t('Yes') },
                { value: 'FALSE', label: t('No') },
              ]"
            />
          </div>
          <BaseTinyEditor
            v-model="form.description"
            editor-id="description"
            :enable-image-map="false"
            :title="t('Description')"
            compact-toolbar
            :full-page="false"
          />
        </div>
      </Fieldset>
      <Fieldset :legend="t('Image')">
        <div class="flex flex-col gap-4">
          <div
            v-if="data.pictureUrl && !deletePicture"
            class="flex flex-wrap items-start gap-4"
          >
            <img
              :src="data.pictureUrl"
              :alt="t('Image')"
              class="max-h-64 max-w-full rounded-lg object-contain"
            />
          </div>
          <BaseCheckbox
            v-if="data.pictureUrl"
            id="delete_picture"
            v-model="deletePicture"
            name="delete_picture"
            :label="t('Delete picture')"
            :disabled="!!selectedFile"
          />
          <Dashboard
            v-if="!deletePicture"
            :uppy="uppy"
            :plugins="['ImageEditor']"
            :props="{ proudlyDisplayPoweredByUppy: false, hideUploadButton: true, height: 320, width: '100%' }"
          />
        </div>
      </Fieldset>
      <LayoutFormButtons>
        <BaseButton
          :label="t(categoryId ? 'Save' : 'Add category')"
          :icon="categoryId ? 'save' : 'folder-plus'"
          :type="categoryId ? 'secondary' : 'success'"
          is-submit
          :is-loading="saving"
        />
        <BaseButton
          :label="t('Cancel')"
          icon="close"
          type="tertiary-alternative"
          :disabled="saving"
          @click="router.push(backRoute)"
        />
      </LayoutFormButtons>
    </form>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, ref, shallowRef, watch } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import Uppy from "@uppy/core"
import { Dashboard } from "@uppy/vue"
import ImageEditor from "@uppy/image-editor"
import Fieldset from "primevue/fieldset"
import Message from "primevue/message"
import SectionHeader from "../layout/SectionHeader.vue"
import LayoutFormButtons from "../layout/LayoutFormButtons.vue"
import BaseInputText from "../basecomponents/BaseInputText.vue"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseSelect from "../basecomponents/BaseSelect.vue"
import BaseRadioButtons from "../basecomponents/BaseRadioButtons.vue"
import BaseTinyEditor from "../basecomponents/BaseTinyEditor.vue"
import BaseCheckbox from "../basecomponents/BaseCheckbox.vue"
import baseService from "../../services/baseService"
import { useNotification } from "../../composables/notification"
import { useUppyLocale } from "../../composables/uppyLocale"
import "@uppy/core/dist/style.css"
import "@uppy/dashboard/dist/style.css"
import "@uppy/image-editor/dist/style.css"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { uppyLocale } = useUppyLocale()
const { showSuccessNotification, showErrorNotification } = useNotification()
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const endpoint = "/admin/course-category-data"
const categoryId = computed(() => Number(route.params.id || 0))
const initialParent = computed(() => Number(route.query.parent || 0))
const data = ref(null)
const form = ref({})
const loading = ref(false)
const saving = ref(false)
const error = ref("")
const deletePicture = ref(false)
const selectedFile = ref(false)
const uppy = shallowRef(
  new Uppy({
    autoProceed: false,
    locale: uppyLocale.value,
    restrictions: {
      maxNumberOfFiles: 1,
      maxFileSize: 10 * 1024 * 1024,
      allowedFileTypes: ["image/jpeg", "image/png", "image/gif", "image/webp"],
    },
  }).use(ImageEditor, { cropperOptions: { viewMode: 1, background: false, autoCropArea: 1, responsive: true } }),
)
uppy.value.on("file-added", () => {
  selectedFile.value = true
})
uppy.value.on("file-removed", () => {
  selectedFile.value = uppy.value.getFiles().length > 0
})
onBeforeUnmount(() => {
  if (typeof uppy.value.close === "function") uppy.value.close({ reason: "unmount" })
  else uppy.value.destroy?.()
})

function listRoute(id) {
  return id ? { name: "CourseCategoryShow", params: { id } } : { name: "CourseCategoryList" }
}
const backRoute = computed(() => listRoute(data.value?.category.parentId ?? initialParent.value))

function displayError(exception) {
  error.value = exception?.response?.data?.error || t("An error occurred. Please try again.")
  showErrorNotification(exception)
}

let generation = 0
async function load() {
  const current = ++generation
  data.value = null
  error.value = ""
  loading.value = true
  deletePicture.value = false
  uppy.value.getFiles().forEach((file) => uppy.value.removeFile(file.id))
  try {
    const response = await baseService.get(
      `${endpoint}/form/${categoryId.value}`,
      { ...context, parent: initialParent.value },
      config,
    )
    if (current !== generation) return
    data.value = response
    form.value = { ...response.category }
  } catch (exception) {
    if (current === generation) displayError(exception)
  } finally {
    if (current === generation) loading.value = false
  }
}
watch([categoryId, initialParent], load, { immediate: true })

async function submit() {
  if (saving.value || !data.value) return
  saving.value = true
  error.value = ""
  try {
    const payload = new FormData()
    for (const key of ["code", "title", "description", "parentId", "authCourseChild"])
      payload.set(key, String(form.value[key] ?? ""))
    const file = uppy.value.getFiles()[0]
    if (file) payload.set("picture", file.data, file.name)
    if (deletePicture.value) payload.set("deletePicture", "1")
    const response = await baseService.post(
      `${endpoint}/save/${categoryId.value}`,
      payload,
      {},
      { ...config, params: context },
    )
    showSuccessNotification(t("Saved."))
    await router.push(listRoute(response.parentId))
  } catch (exception) {
    displayError(exception)
  } finally {
    saving.value = false
  }
}

defineOptions({ name: "CourseCategoryForm" })
</script>
