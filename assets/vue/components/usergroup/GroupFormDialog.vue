<template>
  <Dialog
    v-model:visible="visible"
    :header="group ? t('Edit group') : t('Add')"
    :style="{ width: '40rem', maxWidth: '95vw' }"
    closable
    modal
  >
    <form @submit.prevent="save">
      <BaseInputTextWithVuelidate
        v-model="form.name"
        :label="t('Name')"
        :vuelidate-property="v$.form.name"
        aria-required="true"
        maxlength="255"
      />
      <BaseTinyEditor
        v-model="form.description"
        :full-page="false"
        :title="t('Description')"
        compact-toolbar
        editor-id="groupDescription"
      />
      <BaseInputTextWithVuelidate
        v-model="form.url"
        :label="t('URL')"
        :vuelidate-property="v$.form.url"
      />

      <div
        v-if="group?.hasPicture && !picture"
        class="mb-3"
      >
        <img
          :src="group.image"
          alt=""
          class="mb-2 h-24 w-24 rounded-full object-cover"
        />
        <BaseCheckbox
          id="deletePicture"
          v-model="form.deletePicture"
          :label="t('Remove picture')"
          name="delete_picture"
        />
      </div>
      <BaseFileUpload
        v-if="!picture"
        :label="t('Add a picture')"
        accept="image/*"
        size="small"
        @file-selected="selectPicture"
      />
      <Dashboard
        v-else
        :props="{
          proudlyDisplayPoweredByUppy: false,
          hideUploadButton: true,
          autoOpen: 'imageEditor',
          width: '100%',
          height: 460,
        }"
        :uppy="uppy"
      />

      <div class="p-field mt-2">
        <label
          id="groupPermissions-label"
          for="groupPermissions"
        >
          {{ t("Group permissions") }}
          <span
            aria-hidden="true"
            class="text-danger"
          >
            *
          </span>
        </label>
        <Dropdown
          v-model="form.permissions"
          :invalid="v$.form.permissions.$error"
          :options="permissionsOptions"
          :placeholder="t('Select permission')"
          :pt="{
            label: {
              'aria-describedby': v$.form.permissions.$error ? 'groupPermissions-error' : undefined,
              'aria-required': 'true',
            },
          }"
          aria-labelledby="groupPermissions-label"
          input-id="groupPermissions"
          name="permissions"
          option-label="label"
          option-value="value"
        />
        <small
          v-if="v$.form.permissions.$error"
          id="groupPermissions-error"
          class="mt-1 block text-error"
          role="alert"
        >
          {{ t("Value is required") }}
        </small>
      </div>
      <BaseCheckbox
        id="leaveGroup"
        v-model="form.allowLeave"
        :label="t('Allow members to leave group')"
        class="mt-2"
        name="leaveGroup"
      />

      <div class="mt-4 flex gap-2">
        <BaseButton
          :is-loading="isSaving"
          :label="group ? t('Save') : t('Add')"
          icon="check"
          type="success"
          @click="save"
        />
        <BaseButton
          :label="t('Close')"
          icon="close"
          type="secondary"
          @click="visible = false"
        />
      </div>
    </form>
  </Dialog>
</template>

<script setup>
import { nextTick, onBeforeUnmount, reactive, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import useVuelidate from "@vuelidate/core"
import { required } from "@vuelidate/validators"
import "@uppy/core/dist/style.css"
import "@uppy/dashboard/dist/style.css"
import "@uppy/image-editor/dist/style.css"
import Uppy from "@uppy/core"
import ImageEditor from "@uppy/image-editor"
import { Dashboard } from "@uppy/vue"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseCheckbox from "../basecomponents/BaseCheckbox.vue"
import BaseFileUpload from "../basecomponents/BaseFileUpload.vue"
import BaseInputTextWithVuelidate from "../basecomponents/BaseInputTextWithVuelidate.vue"
import BaseTinyEditor from "../basecomponents/BaseTinyEditor.vue"
import { useNotification } from "../../composables/notification"
import { useUppyLocale } from "../../composables/uppyLocale"
import usergroupService from "../../services/usergroupService"

const SOCIAL_GROUP = 1

const props = defineProps({
  // The details of the group to edit; without them it creates one.
  group: { type: Object, required: false, default: null },
})
const emit = defineEmits(["saved"])
const visible = defineModel("visible", { type: Boolean, required: true })

const { t } = useI18n()
const { uppyLocale } = useUppyLocale()
const { showErrorNotification } = useNotification()

const permissionsOptions = [
  { label: t("Open"), value: 1 },
  { label: t("Closed"), value: 2 },
]
const isSaving = ref(false)
const picture = ref(null)
const isCropping = ref(false)
const form = reactive({
  name: "",
  description: "",
  url: "",
  permissions: null,
  allowLeave: false,
  deletePicture: false,
})
const v$ = useVuelidate({ form: { name: { required }, url: {}, permissions: { required } } }, { form })

const uppy = new Uppy({
  autoProceed: false,
  locale: uppyLocale.value,
  restrictions: { maxNumberOfFiles: 1, allowedFileTypes: ["image/*"] },
})
  .use(ImageEditor, {
    cropperOptions: { viewMode: 1, background: false, autoCropArea: 1, responsive: true, aspectRatio: 1 },
    actions: { cropWidescreen: false, cropWidescreenVertical: false },
  })
  .on("file-editor:start", () => (isCropping.value = true))
  .on("file-editor:complete", () => (isCropping.value = false))
  .on("file-editor:cancel", () => (isCropping.value = false))
  .on("file-removed", () => {
    picture.value = null
    isCropping.value = false
  })

watch(
  visible,
  (isVisible) => {
    if (!isVisible) {
      return
    }
    Object.assign(form, {
      name: props.group?.title ?? "",
      description: props.group?.description ?? "",
      url: props.group?.url ?? "",
      permissions: props.group?.visibility ?? null,
      allowLeave: Boolean(props.group?.allowMembersToLeaveGroup),
      deletePicture: false,
    })
    selectPicture(null)
    v$.value.$reset()
  },
  { immediate: true },
)

async function selectPicture(file) {
  uppy.getFiles().forEach(({ id }) => uppy.removeFile(id))
  if (file) {
    picture.value = file
    // The editor opens for the files that arrive once it is in the page.
    await nextTick()
    uppy.addFile({ name: file.name, type: file.type, data: file })
  }
}

/**
 * The picture with its crop, also when the user did not confirm it in the editor.
 */
async function getPicture() {
  if (isCropping.value) {
    await new Promise((resolve) => {
      uppy.once("file-editor:complete", resolve)
      uppy.getPlugin("ImageEditor").save()
    })
  }
  const { data, name, type } = uppy.getFiles()[0]

  return new File([data], name, { type: data.type || type })
}

async function save() {
  v$.value.$touch()
  if (v$.value.$invalid || isSaving.value) {
    return
  }

  isSaving.value = true
  try {
    const data = {
      title: form.name,
      description: form.description,
      url: form.url,
      visibility: String(form.permissions),
      allowMembersToLeaveGroup: form.allowLeave ? 1 : 0,
    }
    const { id } = props.group
      ? await usergroupService.updateGroup(props.group.id, data)
      : await usergroupService.createGroup({ ...data, groupType: SOCIAL_GROUP })

    if (picture.value) {
      await usergroupService.uploadPicture(id, { picture: await getPicture() })
    } else if (form.deletePicture) {
      await usergroupService.removePicture(id)
    }

    visible.value = false
    emit("saved", id)
  } catch (error) {
    showErrorNotification(error)
  } finally {
    isSaving.value = false
  }
}

onBeforeUnmount(() => uppy.destroy())
</script>
