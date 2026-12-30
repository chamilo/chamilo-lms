<template>
  <BaseDialog
    v-model:is-visible="visible"
    :style="{ width: '500px' }"
    :title="t('Edit submission')"
    @hide="onHide"
  >
    <BaseInputText
      id="edit-submission-title"
      v-model="form.title"
      :label="t('Title')"
      name="title"
    />

    <BaseButton
      v-if="props.item && props.item.downloadUrl"
      :label="t('Download file')"
      :to-url="props.item.downloadUrl"
      class="mb-5"
      icon="download"
      type="primary"
    />

    <BaseTextArea
      id="edit-submission-description"
      v-model="form.description"
      label="Description"
      name="description"
      rows="5"
    />

    <BaseCheckbox
      id="senemail"
      v-model="form.sendMail"
      :label="t('Send mail to student')"
      name="senemail"
    />

    <template #footer>
      <BaseButton
        :label="t('Update')"
        icon="save"
        type="secondary"
        @click="submit"
      />
    </template>
  </BaseDialog>
</template>

<script setup>
import { ref, watch } from "vue"
import { useNotification } from "../../composables/notification"
import assignmentService from "../../services/assignmentService"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseCheckbox from "../basecomponents/BaseCheckbox.vue"
import BaseDialog from "../basecomponents/BaseDialog.vue"
import BaseInputText from "../basecomponents/BaseInputText.vue"
import BaseTextArea from "../basecomponents/BaseTextArea.vue"
import { useI18n } from "vue-i18n"

const props = defineProps({
  modelValue: Boolean,
  item: Object,
})

const emit = defineEmits(["update:modelValue", "updated"])

const visible = ref(false)
const form = ref({
  title: "",
  description: "",
  sendMail: false,
})

const { t } = useI18n()
const notification = useNotification()

watch(
  () => props.modelValue,
  (newVal) => {
    visible.value = newVal
    if (newVal && props.item) {
      form.value.title = props.item.title || ""
      form.value.description = props.item.description || ""
      form.value.sendMail = false
    }
  },
)

function onHide() {
  emit("update:modelValue", false)
}

async function submit() {
  try {
    await assignmentService.updateSubmission(props.item.iid, {
      title: form.value.title,
      description: form.value.description,
      sendMail: form.value.sendMail,
    })
    notification.showSuccessNotification(t("Submission updated!"))
    emit("updated")
    emit("update:modelValue", false)
  } catch (error) {
    notification.showErrorNotification(error)
  }
}
</script>
