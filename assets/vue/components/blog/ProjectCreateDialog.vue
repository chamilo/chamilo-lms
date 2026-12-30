<template>
  <BaseDialog
    v-model:isVisible="visibleProxy"
    :style="{ width: '560px' }"
    :title="t('New project')"
    header-icon="plus"
  >
    <div>
      <BaseInputText
        id="p-title"
        v-model="title"
        :form-submitted="submitted"
        :error-text="t('This field is required')"
        :is-invalid="submitted && !title.trim()"
        :label="t('Title')"
        name="title"
      />
      <BaseInputText
        id="p-sub"
        v-model="subtitle"
        :label="t('Subtitle')"
        name="subtitle"
      />
    </div>
    <template #footer>
      <BaseButton
        :label="t('Create')"
        icon="save"
        type="success"
        @click="submit"
      />
    </template>
  </BaseDialog>
</template>

<script setup>
import { computed, ref } from "vue"
import { useI18n } from "vue-i18n"
import BaseDialog from "../../components/basecomponents/BaseDialog.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"

const { t } = useI18n()
const props = defineProps({ isVisible: { type: Boolean, default: false } })
const emit = defineEmits(["update:isVisible", "submitted"])

const visibleProxy = computed({
  get: () => props.isVisible,
  set: (v) => emit("update:isVisible", v),
})

const title = ref("")
const subtitle = ref("")
const submitted = ref(false)

function submit() {
  submitted.value = true

  if (!title.value.trim()) {
    return
  }

  emit("submitted", { title: title.value.trim(), subtitle: subtitle.value.trim() })
}
</script>
