<template>
  <BaseDialog
    v-model:isVisible="visible"
    :title="dialogTitleComputed"
    :header-icon="headerIconComputed"
    :style="{ width: '560px' }"
    @update:isVisible="(v) => !v && $emit('close')"
  >
    <BaseTextArea
      id="blog-comment"
      v-model="text"
      :placeholder="placeholderComputed"
      label="Comment"
      name="comment"
      rows="5"
      @keydown.ctrl.enter.prevent="submit"
    />
    <small>{{ t("Press Ctrl+Enter to send") }}</small>
    <template #footer>
      <BaseButton
        type="success"
        :icon="confirmIconComputed"
        :label="confirmLabelComputed"
        :disabled="!text.trim()"
        @click="submit"
      />
    </template>
  </BaseDialog>
</template>

<script setup>
import { ref, watch, computed } from "vue"
import { useI18n } from "vue-i18n"
import BaseDialog from "../basecomponents/BaseDialog.vue"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseTextArea from "../basecomponents/BaseTextArea.vue"

const { t } = useI18n()
const emit = defineEmits(["close","submitted"])

const props = defineProps({
  initialText: { type: String, default: "" },
  dialogTitle: { type: String, default: "" },
  confirmLabel: { type: String, default: "" },
  headerIcon: { type: String, default: "" },
  placeholder: { type: String, default: "" },
})

const visible = ref(true)
const text = ref(props.initialText)

// Sync when parent changes initialText between openings
watch(() => props.initialText, (v) => { text.value = v || "" })

// Compute fallbacks to keep previous UX intact
const dialogTitleComputed = computed(() => props.dialogTitle || t("Add comment"))
const confirmLabelComputed = computed(() => props.confirmLabel || t("Send"))
const headerIconComputed = computed(() => props.headerIcon || "comment")
const placeholderComputed = computed(() => props.placeholder || t("Write your comment here..."))
const confirmIconComputed = computed(() => (props.confirmLabel ? "save" : "send"))

function close(){ visible.value=false; emit("close") }
function submit(){
  if (!text.value.trim()) return
  emit("submitted", { text: text.value.trim() })
  close()
}
</script>
