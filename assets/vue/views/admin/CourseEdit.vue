<template>
  <div class="flex flex-col gap-6">
    <SectionHeader
      :title="t('Edit course information')"
      :show-student-view-button="false"
    >
      <div class="flex flex-wrap justify-end gap-1">
        <BaseButton
          :label="t('Back')"
          icon="back"
          only-icon
          size="small"
          type="tertiary-alternative-text"
          :route="{ name: 'AdminCourseList' }"
        />
        <BaseButton
          v-if="data"
          :label="t('Course homepage')"
          icon="home"
          only-icon
          size="small"
          type="primary-text"
          :route="{ name: 'CourseHome', params: { id: data.id } }"
        />
        <BaseButton
          v-if="data"
          :label="t('Information')"
          icon="information"
          only-icon
          size="small"
          type="primary-text"
          :route="{ name: 'AdminCourseInformation', params: { id: data.id } }"
        />
      </div>
    </SectionHeader>
    <p
      v-if="loading"
      role="status"
    >
      {{ t("Loading...") }}
    </p>
    <BaseMessage
      v-if="errorMessage"
      type="danger"
      variant="light"
      >{{ errorMessage }}</BaseMessage
    >
    <div
      v-if="data"
      class="flex w-full flex-col gap-6"
    >
      <h3 class="text-lg font-semibold">{{ data.course.title }} (#{{ data.id }} · {{ data.code }})</h3>
      <BaseRouteTabs
        :tabs="tabs"
        :selected-tab="catalogueView ? 1 : 0"
      />
      <BaseMessage
        v-if="data.shared && !catalogueView"
        type="warning"
        variant="light"
      >
        {{ t("This course is shared by several portals. General changes affect the shared course.") }}
        <div
          v-for="url in data.urls"
          :key="url"
        >
          {{ url }}
        </div>
      </BaseMessage>
      <template v-if="!catalogueView">
        <form
          class="flex flex-col gap-6"
          ref="generalForm"
          :inert="busy"
          @submit.prevent="saveChanges"
        >
          <Fieldset :legend="t('Course information')">
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
              <BaseInputText
                id="title"
                v-model="form.title"
                name="title"
                :label="t('Title')"
                required
                show-required-marker
                maxlength="255"
              />
              <BaseInputText
                id="real_code"
                :model-value="data.code"
                :label="t('Code')"
                disabled
              />
              <BaseInputText
                id="visual_code"
                v-model="form.visual_code"
                name="visual_code"
                :label="t('Visual code')"
                :help-text="t('Only letters (a-z) and numbers (0-9)')"
                :maxlength="data.codeMaxLength"
                :pattern="form.visual_code === originalCourse.visual_code ? undefined : '[a-zA-Z0-9]+'"
                :required="form.visual_code !== originalCourse.visual_code"
              />
              <BaseMultiSelect
                v-model="form.course_categories"
                input-id="course_categories"
                :label="t('Categories')"
                :options="data.categories"
                option-label="label"
                option-value="value"
                filter
              />
              <BaseAutocomplete
                id="course_teachers"
                v-model="form.course_teachers"
                :label="t('Teachers')"
                :search="searchTeachers"
                option-label="label"
                is-multiple
              />
              <BaseInputText
                id="department_name"
                v-model="form.department_name"
                name="department_name"
                :label="t('Department')"
                maxlength="30"
              />
              <BaseInputText
                id="department_url"
                v-model="form.department_url"
                name="department_url"
                :label="t('Department URL')"
                maxlength="255"
              />
              <BaseSelect
                v-if="data.languages.length > 0"
                id="course_language"
                v-model="form.course_language"
                name="course_language"
                :label="t('Language')"
                :options="data.languages"
                required
                show-required-marker
              />
              <BaseSelect
                v-if="data.rooms.length"
                id="room_id"
                v-model="form.room_id"
                name="room_id"
                :label="t('Default room')"
                :options="data.rooms"
                filter
                allow-clear
              />
              <BaseCheckbox
                id="add_teachers_to_sessions_courses"
                v-model="form.add_teachers_to_sessions_courses"
                name="add_teachers_to_sessions_courses"
                :label="t('Teachers will be added as tutors in all course sessions.')"
                :disabled="!data.canPropagate && !form.add_teachers_to_sessions_courses"
              />
            </div>
            <BaseMessage
              v-if="!data.canPropagate"
              type="warning"
              variant="light"
            >
              {{ t("Some sessions belong to another portal. Automatic tutor updates are unavailable.") }}
            </BaseMessage>
          </Fieldset>
          <Fieldset :legend="t('Course access')">
            <div class="flex flex-col gap-4">
              <BaseRadioButtons
                v-model="form.visibility"
                name="visibility"
                :title="t('Course access')"
                :options="data.visibilityOptions"
              />
              <BaseRadioButtons
                v-model="form.subscribe"
                name="subscribe"
                :title="t('Subscription')"
                :options="[
                  { value: 1, label: t('Allowed') },
                  { value: 0, label: t('This function is only available to trainers') },
                ]"
              />
              <BaseRadioButtons
                v-model="form.unsubscribe"
                name="unsubscribe"
                :title="t('Unsubscribe')"
                :options="[
                  { value: 1, label: t('Users are allowed to unsubscribe from this course') },
                  { value: 0, label: t('Users are not allowed to unsubscribe from this course') },
                ]"
              />
            </div>
          </Fieldset>
          <Fieldset :legend="t('Settings')">
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
              <BaseInputText
                id="disk_quota"
                v-model="form.disk_quota"
                name="disk_quota"
                :label="`${t('Disk Space')} (MB)`"
                type="number"
                min="0"
                max="2147483647"
                step="1"
              />
              <BaseInputText
                id="video_url"
                v-model="form.video_url"
                name="video_url"
                :label="t('Video URL')"
                maxlength="255"
              />
              <BaseCheckbox
                id="sticky"
                v-model="form.sticky"
                name="sticky"
                :label="t('Special course')"
              />
              <BaseInputText
                v-if="data.showDuration"
                id="duration"
                v-model="form.duration"
                name="duration"
                :label="t('Duration (minutes)')"
                type="number"
                min="0"
                max="35791394"
                step="any"
              />
            </div>
          </Fieldset>
        </form>
        <Fieldset
          :legend="t('Course picture')"
          :inert="busy"
        >
          <div class="flex flex-col gap-4">
            <div class="grid items-start gap-4 lg:grid-cols-2">
              <div class="min-w-0">
                <Dashboard
                  :uppy="uppy"
                  :plugins="['ImageEditor']"
                  :props="{
                    proudlyDisplayPoweredByUppy: false,
                    hideUploadButton: true,
                    height: 460,
                    width: '100%',
                  }"
                />
              </div>
              <div class="min-w-0 rounded-lg border border-gray-25 bg-white p-3">
                <div class="mb-3 font-semibold text-gray-90">{{ t("Preview") }}</div>
                <BaseMessage
                  v-if="removePicture"
                  type="warning"
                  variant="light"
                >
                  {{ t("Pending") }} · {{ t("Delete picture") }}
                </BaseMessage>
                <img
                  v-else
                  :src="stagedPreview || pictureUrl"
                  :alt="t('Course picture')"
                  class="aspect-video w-full rounded-lg object-cover"
                />
              </div>
            </div>
            <LayoutFormButtons class="flex-wrap">
              <BaseButton
                v-if="stagedPreview"
                :label="t('Cancel')"
                icon="delete"
                type="danger-text"
                :disabled="busy"
                @click="resetPicture"
              />
              <BaseButton
                v-else-if="data.pictureRevision.length"
                :label="removePicture ? t('Undo') : t('Delete picture')"
                :icon="removePicture ? 'back' : 'delete'"
                type="danger-text"
                :disabled="busy"
                @click="togglePictureRemoval"
              />
            </LayoutFormButtons>
          </div>
        </Fieldset>
        <Fieldset
          v-if="data.sessions.length"
          :inert="busy"
          :legend="t('Tutors')"
        >
          <div
            v-for="session in data.sessions"
            :key="session.id"
            class="flex flex-col gap-4 border-b border-gray-25 py-4"
          >
            <BaseAppLink
              class="font-semibold text-primary"
              :to="{ name: 'AdminSessionOverview', query: { id_session: session.id } }"
            >
              {{ session.title }}
            </BaseAppLink>
            <BaseAutocomplete
              :id="`session_coaches_${session.id}`"
              v-model="sessionValues[session.id]"
              :label="t('Tutors')"
              :search="searchCoaches"
              option-label="label"
              is-multiple
            />
          </div>
        </Fieldset>
        <Fieldset
          v-if="data.extraFields.length"
          :inert="busy"
          :legend="t('Extra fields')"
        >
          <div class="grid grid-cols-1 items-start gap-4 md:grid-cols-2">
            <div
              v-for="field in data.extraFields"
              :key="field.variable"
              class="min-w-0"
              :class="{ 'md:col-span-2': [2, 3, 8, 9, 10, 13, 16, 18, 24, 25, 26, 27].includes(field.valueType) }"
            >
              <div v-if="field.readOnly && 9 !== field.valueType">
                <label class="block font-semibold">{{ field.displayText }}</label>
                <p>{{ field.fileExists ? t("Current file") : frozenLabel(field) || "—" }}</p>
                <small class="text-caption text-gray-90">
                  {{ readOnlyMessage(field.readOnlyReason) }}
                </small>
              </div>
              <BaseMultiSelect
                v-else-if="5 === field.valueType"
                v-model="extraValues[field.variable]"
                :input-id="`extra_${field.variable}`"
                :label="field.displayText"
                :options="field.options"
                option-label="label"
                option-value="value"
                :filter="field.options.length > 0"
                :show-toggle-all="field.options.length > 0"
                :show-required-marker="field.required"
                :is-invalid="Boolean(fieldErrors[field.variable])"
                :error-text="fieldErrors[field.variable] || ''"
              />
              <ExtraFieldInput
                v-else
                v-model="extraValues[field.variable]"
                :field="field"
                :disabled="field.readOnly"
                :is-invalid="Boolean(fieldErrors[field.variable])"
                :error-text="fieldErrors[field.variable] || ''"
              />
              <small
                v-if="!field.readOnly && [16, 18].includes(field.valueType)"
                class="text-caption text-gray-90"
              >
                {{
                  t("Allowed file formats: {0}", [
                    16 === field.valueType
                      ? "JPG, JPEG, PNG, GIF"
                      : "PDF, TXT, DOC(X), XLS(X), PPT(X), ODT, ODS, ODP, JPG, JPEG, PNG, GIF",
                  ])
                }}
                (5 MiB)
              </small>
              <small
                v-if="fieldErrors[field.variable] && (field.readOnly || [8, 24, 25, 26, 27].includes(field.valueType))"
                class="p-error"
                >{{ fieldErrors[field.variable] }}</small
              >
            </div>
          </div>
        </Fieldset>
        <div
          class="sticky bottom-0 z-10 flex flex-wrap items-center justify-end gap-3 border-t border-gray-25 bg-white p-3 shadow"
        >
          <div
            class="me-auto min-w-0 flex-1"
            aria-live="polite"
          >
            <p
              v-if="errorMessage"
              class="p-error"
            >
              {{ errorMessage }}
            </p>
            <p
              v-if="completedSections.length"
              class="text-sm"
            >
              {{ t("Changes saved") }} · {{ completedSections.join(", ") }}
            </p>
            <p
              v-if="pendingSections.length"
              class="text-sm"
            >
              {{ t("Pending") }} · {{ pendingSections.join(", ") }}
            </p>
          </div>
          <BaseButton
            id="save-course-changes"
            :label="busy ? t('Saving...') : t('Save changes')"
            icon="save"
            type="success"
            :disabled="busy || !editorDirty"
            :is-loading="busy"
            @click="saveChanges"
          />
        </div>
      </template>
      <form
        v-else
        class="flex flex-col gap-4"
        @submit.prevent="saveCatalogue"
      >
        <BaseMessage
          type="info"
          variant="light"
        >
          {{
            t(
              "Select classes for which this course will be visible for subscription in the catalogue. Subscription rules still apply apart from it being visible in the catalogue.",
            )
          }}
        </BaseMessage>
        <BaseMessage
          v-if="!data.canEditCatalogue"
          type="warning"
          variant="light"
        >
          {{ t("Some classes are outside this portal. Catalogue access is read-only. Only local classes are listed.") }}
        </BaseMessage>
        <div v-if="!data.canEditCatalogue">
          <strong>{{ t("User groups") }}</strong>
          <ul
            v-if="localCatalogueGroups.length"
            class="list-disc ps-6"
          >
            <li
              v-for="group in localCatalogueGroups"
              :key="group.value"
            >
              {{ group.label }}
            </li>
          </ul>
          <p v-else>—</p>
        </div>
        <BaseCheckbox
          :disabled="!data.canEditCatalogue"
          id="catalogue_global"
          name="catalogue_global"
          v-model="catalogueGlobal"
          :label="t('Visible in the catalogue for all users')"
        />
        <BaseMultiSelect
          v-if="!catalogueGlobal && data.canEditCatalogue"
          input-id="selected_usergroups"
          v-model="catalogueGroups"
          :options="data.groups"
          option-label="label"
          option-value="value"
          :label="t('User groups')"
          filter
        />
        <LayoutFormButtons class="flex-wrap">
          <BaseButton
            :label="t('Save')"
            icon="save"
            type="success"
            :disabled="busy || !catalogueDirty || !data.canEditCatalogue"
            is-submit
          />
        </LayoutFormButtons>
      </form>
    </div>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, reactive, ref, shallowRef, watch } from "vue"
import { useI18n } from "vue-i18n"
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRoute } from "vue-router"
import Uppy from "@uppy/core"
import { Dashboard } from "@uppy/vue"
import ImageEditor from "@uppy/image-editor"
import Fieldset from "primevue/fieldset"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import LayoutFormButtons from "../../components/layout/LayoutFormButtons.vue"
import BaseAppLink from "../../components/basecomponents/BaseAppLink.vue"
import BaseAutocomplete from "../../components/basecomponents/BaseAutocomplete.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import BaseMultiSelect from "../../components/basecomponents/BaseMultiSelect.vue"
import BaseRadioButtons from "../../components/basecomponents/BaseRadioButtons.vue"
import BaseRouteTabs from "../../components/basecomponents/BaseRouteTabs.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import ExtraFieldInput from "../../components/admin/ExtraFieldInput.vue"
import baseService from "../../services/baseService"
import { useNotification } from "../../composables/notification"
import { useConfirmation } from "../../composables/useConfirmation"
import { useUppyLocale } from "../../composables/uppyLocale"

import "@uppy/core/dist/style.css"
import "@uppy/dashboard/dist/style.css"
import "@uppy/image-editor/dist/style.css"

const { t } = useI18n()
const route = useRoute()
const { showSuccessNotification, showWarningNotification, showErrorNotification } = useNotification()
const { requireConfirmation } = useConfirmation()
const { uppyLocale } = useUppyLocale()
const requestConfig = { skipCourseContext: true }
const context = { cid: 0, sid: 0, gid: 0 }
const data = ref(null)
const form = reactive({})
const originalCourse = ref({})
const extraValues = reactive({})
const extraOriginal = reactive({})
const extraInitialDisplay = reactive({})
const fieldErrors = reactive({})
const sessionValues = reactive({})
const sessionOriginal = reactive({})
const catalogueGroups = ref([])
const catalogueGlobal = ref(false)
const loading = ref(false)
const busy = ref(false)
const generalForm = ref(null)
const removePicture = ref(false)
const completedSections = ref([])
const errorMessage = ref("")
const pictureUrl = ref("")
const stagedPreview = ref("")
const catalogueView = computed(() => route.query.view === "catalogue_access")
const tabs = computed(() => [
  { title: t("Edit course information"), to: { name: "AdminCourseEdit", params: { id: route.params.id } } },
  {
    title: t("Catalogue access"),
    to: { name: "AdminCourseEdit", params: { id: route.params.id }, query: { view: "catalogue_access" } },
  },
])
const clone = (value) => JSON.parse(JSON.stringify(value))
const same = (first, second) => JSON.stringify(first) === JSON.stringify(second)
const sortedIds = (items) => [...new Set(items.map(Number))].sort((a, b) => a - b)
const teacherIds = (items) => sortedIds(items.map((item) => item.id))
const endpoint = (section) => `/admin/course-edit-${section}/${data.value.id}`
const getData = (id) => baseService.get(`/admin/course-edit-data/${id}`, context, requestConfig)
const post = (section, payload) =>
  baseService.post(endpoint(section), payload, {}, { ...requestConfig, params: context })

const uppy = shallowRef(
  new Uppy({
    autoProceed: false,
    locale: uppyLocale.value,
    restrictions: {
      maxNumberOfFiles: 1,
      maxFileSize: 10 * 1024 * 1024,
      allowedFileTypes: ["image/jpeg", "image/png", "image/gif", "image/webp"],
    },
  }).use(ImageEditor, {
    cropperOptions: { viewMode: 1, background: false, autoCropArea: 1, responsive: true },
    actions: {
      revert: true,
      rotate: true,
      granularRotate: true,
      flip: true,
      zoomIn: true,
      zoomOut: true,
      cropSquare: true,
      cropWidescreen: true,
      cropWidescreenVertical: true,
    },
  }),
)

function revokePreview() {
  if (stagedPreview.value) URL.revokeObjectURL(stagedPreview.value)
  stagedPreview.value = ""
}

uppy.value.on("restriction-failed", (_file, error) => {
  removePicture.value = false
  displayError(error)
})
uppy.value.on("file-added", (file) => {
  removePicture.value = false
  errorMessage.value = ""
  revokePreview()
  stagedPreview.value = URL.createObjectURL(file.data)
})
uppy.value.on("file-removed", revokePreview)
uppy.value.on("file-editor:complete", (file) => {
  if (file?.data) {
    revokePreview()
    stagedPreview.value = URL.createObjectURL(file.data)
  }
})

onBeforeUnmount(() => {
  window.removeEventListener("beforeunload", warnBeforeUnload)
  revokePreview()
  if (typeof uppy.value.close === "function") uppy.value.close({ reason: "unmount" })
})

function resetPicture() {
  removePicture.value = false
  uppy.value.getFiles().forEach((file) => uppy.value.removeFile(file.id))
  revokePreview()
}

function copyGeneral(response) {
  originalCourse.value = clone(response.course)
  Object.assign(form, clone(response.course), {
    course_teachers: clone(response.teachers),
    disk_quota: response.course.disk_quota === null ? "" : String(response.course.disk_quota),
    duration: response.course.duration == null ? "" : String(response.course.duration / 60),
  })
}

function copyExtras(response) {
  for (const field of response.extraFields) {
    const value = clone(field.initialValue)
    extraOriginal[field.variable] = clone(field.fileRevision ?? value)
    let display = clone(value)
    if (6 === field.valueType && /^\d{4}-\d{2}-\d{2}$/.test(display)) display = `${display}T00:00:00`
    else if (7 === field.valueType && typeof display === "string") display = display.replace(" ", "T")
    extraValues[field.variable] = display
    extraInitialDisplay[field.variable] = clone(display)
  }
}

function copySessions(response, preserveDirty = false) {
  for (const session of response.sessions) {
    if (preserveDirty && sessionOriginal[session.id] && coachesDirty(session.id)) continue
    sessionValues[session.id] = clone(session.coaches)
    sessionOriginal[session.id] = teacherIds(session.coaches)
  }
}

function copyCatalogue(response) {
  catalogueGroups.value = sortedIds(response.selectedGroups)
  catalogueGlobal.value = response.globalCatalogueEntry
}

function displayError(error) {
  errorMessage.value = error?.response?.data?.error || t("An error occurred. Please try again.")
  showErrorNotification(error)
}

let loadGeneration = 0
watch(
  () => route.params.id,
  async (id) => {
    const generation = ++loadGeneration
    completedSections.value = []
    data.value = null
    loading.value = true
    errorMessage.value = ""
    resetPicture()
    try {
      const response = await getData(id)
      if (generation !== loadGeneration) return
      data.value = response
      copyGeneral(response)
      copyExtras(response)
      copySessions(response)
      copyCatalogue(response)
      pictureUrl.value = response.pictureUrl
    } catch (error) {
      if (generation === loadGeneration) displayError(error)
    } finally {
      if (generation === loadGeneration) loading.value = false
    }
  },
  { immediate: true },
)

function generalChanges() {
  const current = {
    ...form,
    course_categories: sortedIds(form.course_categories || []),
    course_teachers: teacherIds(form.course_teachers || []),
    disk_quota: form.disk_quota === "" ? null : Number(form.disk_quota),
    room_id: form.room_id == null ? null : Number(form.room_id),
    duration:
      form.duration === ""
        ? null
        : form.duration === String(originalCourse.value.duration / 60)
          ? originalCourse.value.duration
          : Math.round(Number(form.duration) * 60),
  }
  const changes = {}
  const original = {}
  for (const [key, value] of Object.entries(originalCourse.value)) {
    if (!same(current[key], value)) {
      changes[key] = current[key]
      original[key] = value
    }
  }
  return { changes, original }
}

const generalDirty = computed(() => !!data.value && Object.keys(generalChanges().changes).length > 0)
const localCatalogueGroups = computed(() => {
  const selected = new Set(data.value?.selectedGroups ?? [])
  return (data.value?.groups ?? []).filter((group) => selected.has(group.value))
})

const catalogueDirty = computed(
  () =>
    !!data.value &&
    (catalogueGlobal.value !== data.value.globalCatalogueEntry ||
      !same(sortedIds(catalogueGroups.value), sortedIds(data.value.selectedGroups))),
)
const changedExtras = computed(() =>
  (data.value?.extraFields || []).filter(
    (field) =>
      !field.readOnly &&
      field.valueType !== 9 &&
      !same(extraValues[field.variable], extraInitialDisplay[field.variable]),
  ),
)
const extraDirty = computed(() => changedExtras.value.length > 0)

function coachesDirty(id) {
  return !same(teacherIds(sessionValues[id] || []), sessionOriginal[id] || [])
}

const dirtySessions = computed(() => (data.value?.sessions || []).filter((session) => coachesDirty(session.id)))
const pendingSections = computed(() => {
  const labels = []
  if (generalDirty.value) labels.push(t("Course information"))
  if (extraDirty.value) labels.push(t("Extra fields"))
  if (dirtySessions.value.length) labels.push(t("Tutors"))
  if (removePicture.value || stagedPreview.value) labels.push(t("Course picture"))
  return labels
})
const editorDirty = computed(() => pendingSections.value.length > 0)
const unsaved = computed(() => editorDirty.value || catalogueDirty.value)

function warnBeforeUnload(event) {
  if (!unsaved.value && !busy.value) return
  event.preventDefault()
  event.returnValue = true
}
window.addEventListener("beforeunload", warnBeforeUnload)

function confirmNavigation() {
  if (busy.value) return false
  if (!unsaved.value) return true
  return new Promise((resolve) =>
    requireConfirmation({
      message: t("You have unsaved changes. Leave anyway?"),
      accept: () => resolve(true),
      reject: () => resolve(false),
    }),
  )
}
onBeforeRouteLeave(confirmNavigation)
onBeforeRouteUpdate(confirmNavigation)

async function saveChanges() {
  if (busy.value || !editorDirty.value || !generalForm.value?.reportValidity()) return
  busy.value = true
  errorMessage.value = ""
  completedSections.value = []
  Object.keys(fieldErrors).forEach((key) => delete fieldErrors[key])
  let section = ""
  const completed = []
  try {
    // Save explicit tutor selections before automatic propagation adds course teachers.
    for (const session of dirtySessions.value) {
      section = t("Tutors") + " · " + session.title
      await saveCoaches(session.id)
      completed.push(section)
    }
    if (generalDirty.value) {
      section = t("Course information")
      await saveGeneral()
      completed.push(section)
    }
    if (extraDirty.value) {
      section = t("Extra fields")
      await saveExtras()
      completed.push(section)
    }
    // Never delete an existing picture until all preceding changes have succeeded.
    if (removePicture.value || stagedPreview.value) {
      section = t("Course picture")
      await savePicture()
      completed.push(section)
    }
    showSuccessNotification(t("Changes saved"))
  } catch (error) {
    completedSections.value = completed
    if (error?.response?.data?.fieldErrors) Object.assign(fieldErrors, error.response.data.fieldErrors)
    const reason = error?.response?.data?.error || (error?.response ? t("Saving failed.") : error?.message)
    errorMessage.value = [section, reason || t("Saving failed.")].join(" · ")
    showErrorNotification(errorMessage.value)
  } finally {
    busy.value = false
  }
}

async function saveGeneral() {
  const result = await post("action", generalChanges())
  const fresh = await getData(data.value.id)
  copyGeneral(fresh)
  copySessions(fresh, true)
  Object.assign(data.value, {
    course: fresh.course,
    teachers: fresh.teachers,
    categories: fresh.categories,
    rooms: fresh.rooms,
    languages: fresh.languages,
    sessions: fresh.sessions,
    canPropagate: fresh.canPropagate,
  })
  if (result.visualCodeInUse) showWarningNotification(t("This visual code is already used by another course."))
}

async function saveCatalogue() {
  if (busy.value || !catalogueDirty.value || !data.value.canEditCatalogue) return
  busy.value = true
  errorMessage.value = ""
  try {
    const groups = catalogueGlobal.value ? [] : sortedIds(catalogueGroups.value)
    await post("catalogue-action", {
      groups,
      original: sortedIds(data.value.selectedGroups),
      global: catalogueGlobal.value,
      originalGlobal: data.value.globalCatalogueEntry,
    })
    data.value.selectedGroups = groups
    data.value.globalCatalogueEntry = catalogueGlobal.value
    catalogueGroups.value = groups
    showSuccessNotification(t("Saved."))
  } catch (error) {
    displayError(error)
  } finally {
    busy.value = false
  }
}

async function saveCoaches(id) {
  const selected = teacherIds(sessionValues[id])
  await post("coaches-action", { sessionId: id, coaches: selected, original: sessionOriginal[id] })
  sessionOriginal[id] = selected
}

function searchTeachers(query) {
  return baseService.get(endpoint("search-data"), { ...context, q: query, type: "teachers" }, requestConfig)
}
function searchCoaches(query) {
  return baseService.get(endpoint("search-data"), { ...context, q: query, type: "coaches" }, requestConfig)
}

function readOnlyMessage(reason) {
  switch (reason) {
    case "duplicate_rows":
      return t("This field has multiple stored values. Review the duplicate records before editing.")
    case "checkbox_options":
      return t("The stored checkbox value does not identify individual options.")
    case "asset_url":
      return t("This file has no safe local preview.")
    case "missing_options":
      return t("No choices are configured for this field.")
    case "unknown_option":
      return t("A saved choice is no longer available. The original value has been preserved.")
    default:
      return t("Read only")
  }
}

function frozenLabel(field) {
  const values = Array.isArray(field.initialValue) ? field.initialValue : [field.initialValue]
  return values
    .map((value) => field.options.find((option) => String(option.value ?? option.id) === String(value))?.label ?? value)
    .join(", ")
}

function localDate(value, includeTime) {
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return String(value)
  const pad = (n) => String(n).padStart(2, "0")
  const day = `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`
  return includeTime ? `${day} ${pad(date.getHours())}:${pad(date.getMinutes())}` : day
}

function appendExtra(payload, field) {
  const key = `extra_${field.variable}`
  const value = extraValues[field.variable]
  if ([16, 18].includes(field.valueType)) {
    if (value instanceof File) payload.set(key, value, value.name)
    else if (value?.remove) payload.set(`${key}_remove`, "1")
  } else if ([24, 25].includes(field.valueType)) {
    const [address, coordinates] = Array.isArray(value) ? value : [value || "", ""]
    if (address) payload.set(key, address)
    if (coordinates) payload.set(`${key}_coordinates`, coordinates)
  } else if ([8, 26, 27].includes(field.valueType)) {
    const [first, second, third] = Array.isArray(value) ? value : ["", "", ""]
    if (first || second || third) {
      payload.set(`${key}[${key}]`, first || "")
      payload.set(`${key}[${key}_second]`, second || "")
      if (27 === field.valueType) payload.set(`${key}[${key}_third]`, third || "")
    }
  } else if ([6, 7].includes(field.valueType)) {
    if (value) payload.set(key, localDate(value, 7 === field.valueType))
  } else if (Array.isArray(value)) {
    value.forEach((entry) => payload.append(`${key}[]`, String(entry)))
  } else if (value !== null && value !== undefined && value !== "") {
    payload.set(key, String(value))
  }
}

async function saveExtras() {
  const payload = new FormData()
  const original = {}
  for (const field of changedExtras.value) {
    payload.append("changed_fields[]", field.variable)
    original[field.variable] = extraOriginal[field.variable]
    appendExtra(payload, field)
  }
  payload.set("original", JSON.stringify(original))
  await post("extra-action", payload)
  const fresh = await getData(data.value.id)
  data.value.extraFields = fresh.extraFields
  copyExtras(fresh)
}

function togglePictureRemoval() {
  if (removePicture.value) {
    removePicture.value = false
    return
  }
  requireConfirmation({
    message: t("Delete picture"),
    accept: () => {
      if (!busy.value && !stagedPreview.value) removePicture.value = true
    },
  })
}

async function savePicture() {
  const file = uppy.value.getFiles()[0]
  const payload = new FormData()
  const revision = data.value.pictureRevision
  payload.set("original", JSON.stringify(revision))
  if (file) payload.set("picture", file.data, file.name)
  else if (removePicture.value) payload.set("delete", "1")
  else throw new Error(t("The picture could not be uploaded"))
  const result = await post("picture-action", payload)
  if (
    !Array.isArray(result?.pictureRevision) ||
    !result.pictureUrl ||
    (file ? !result.pictureRevision.length || same(result.pictureRevision, revision) : result.pictureRevision.length)
  ) {
    throw new Error(t("The picture could not be uploaded"))
  }
  data.value.pictureRevision = result.pictureRevision
  data.value.pictureUrl = result.pictureUrl
  pictureUrl.value = `${result.pictureUrl}${result.pictureUrl.includes("?") ? "&" : "?"}v=${Date.now()}`
  resetPicture()
}
</script>
