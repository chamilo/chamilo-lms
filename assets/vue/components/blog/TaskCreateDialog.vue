<template>
  <BaseDialog
    v-model:isVisible="visible"
    :header-icon="headerIconComputed"
    :style="{ width: '560px' }"
    :title="dialogTitleComputed"
    @update:isVisible="(v) => !v && $emit('close')"
  >
    <div>
      <BaseInputText
        id="t-title"
        v-model="title"
        :form-submitted="submitted"
        :error-text="t('This field is required')"
        :is-invalid="submitted && !title.trim()"
        :label="t('Title')"
        name="title"
      />
      <BaseInputText
        id="t-desc"
        v-model="description"
        :label="t('Description')"
        name="description"
      />
      <BaseColorPicker
        v-model="color"
        :label="t('Color')"
        class="field"
      />
      <BaseSelect
        v-if="isEdit && canEditStatusTemplate"
        id="t-system"
        v-model="systemTask"
        :label="t('Template type')"
        :options="templateTypeOptions"
        name="system_task"
      />
    </div>
    <template #footer>
      <BaseButton
        :isLoading="saving"
        :label="isEdit ? t('Save') : t('Create')"
        icon="save"
        type="success"
        @click="submit"
      />
    </template>
  </BaseDialog>
</template>

<script setup>
import Color from "colorjs.io"
import { computed, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import BaseDialog from "../basecomponents/BaseDialog.vue"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseInputText from "../basecomponents/BaseInputText.vue"
import BaseColorPicker from "../basecomponents/BaseColorPicker.vue"
import BaseSelect from "../basecomponents/BaseSelect.vue"
import service from "../../services/blogs"

const DEFAULT_COLOR = "#0ea5e9"

const { t } = useI18n()
const emit = defineEmits(["close", "created", "saved"])

const props = defineProps({
  mode: { type: String, default: "create" },
  initial: { type: Object, default: () => ({ title: "", description: "", color: "#0ea5e9", system: false }) },
  taskId: { type: Number, default: null },
  canEditStatusTemplate: { type: Boolean, default: true }, // teacher/creator only
})

const visible = ref(true)
const submitted = ref(false)
const saving = ref(false)

const isEdit = computed(() => props.mode === "edit")

const templateTypeOptions = computed(() => [
  { label: t("Task"), value: 0 },
  { label: t("System"), value: 1 },
])

/**
 * Converts a stored colour into the object that BaseColorPicker needs.
 *
 * @param {string|undefined} value
 * @returns {Color}
 */
function toColor(value) {
  try {
    return new Color(value || DEFAULT_COLOR)
  } catch {
    return new Color(DEFAULT_COLOR)
  }
}

const title = ref(props.initial.title || "")
const description = ref(props.initial.description || "")
const color = ref(toColor(props.initial.color))
const systemTask = ref(Number(!!props.initial.system))

watch(
  () => props.initial,
  (v) => {
    title.value = v?.title || ""
    description.value = v?.description || ""
    color.value = toColor(v?.color)
    systemTask.value = Number(!!v?.system)
  },
  { deep: true },
)

const dialogTitleComputed = computed(() => (isEdit.value ? t("Edit task") : t("New task")))
const headerIconComputed = computed(() => (isEdit.value ? "pencil" : "plus"))

function close() {
  visible.value = false
  emit("close")
}

async function submit() {
  submitted.value = true
  if (!title.value.trim()) return
  saving.value = true
  try {
    if (isEdit.value && props.taskId) {
      await service.updateTask(props.taskId, {
        title: title.value.trim(),
        description: description.value,
        color: color.value.toString({ format: "hex", collapse: false }),
        ...(props.canEditStatusTemplate ? { systemTask: !!systemTask.value } : {}),
      })
      emit("saved")
    } else {
      await service.createTask({
        title: title.value.trim(),
        description: description.value,
        color: color.value.toString({ format: "hex", collapse: false }),
        systemTask: !!systemTask.value,
      })
      emit("created")
    }
    close()
  } finally {
    saving.value = false
  }
}
</script>
