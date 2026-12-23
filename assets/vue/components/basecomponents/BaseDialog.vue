<script setup>
import { computed, ref } from "vue"
import Dialog from "primevue/dialog"
import { useI18n } from "vue-i18n"
import { buttonTypeValidator, iconValidator } from "./validators"
import BaseIcon from "./BaseIcon.vue"
import BaseButton from "./BaseButton.vue"

const { t } = useI18n()

const isVisible = defineModel("isVisible", {
  required: true,
  type: Boolean,
})

const props = defineProps({
  title: {
    type: String,
    required: true,
  },
  headerIcon: {
    type: String,
    default: "",
    validator: (value) => {
      if (value === "") {
        return true
      }
      return iconValidator(value)
    },
  },
  showCloseButton: {
    type: Boolean,
    default: true,
  },
  closeLabel: {
    type: String,
    default: "",
  },
  closeIcon: {
    type: String,
    default: "close",
    validator: iconValidator,
  },
  closeType: {
    type: String,
    default: "tertiary-alternative",
    validator: buttonTypeValidator,
  },
  showHeaderCloseButton: {
    type: Boolean,
    default: true,
  },
})

const innerCloseLabel = computed(() => (props.closeLabel === "" ? t("Cancel") : props.closeLabel))

const dialog = ref(null)

const textFieldSelector = [
  'input:not([type="hidden"], [type="file"], [type="checkbox"], [type="radio"], .p-datepicker-input)',
  "textarea",
]
  .map((field) => `${field}:not([disabled], [readonly])`)
  .join(", ")

/**
 * Keeps the focus in the form when the opening animation ends.
 *
 * At that moment PrimeVue focuses the [autofocus] element of the dialog or, without one, the header close
 * button: a space typed in a field then closed the dialog. A date field is not a default target, because
 * its calendar opens on focus.
 */
function markInitialFocus() {
  const content = dialog.value?.content

  if (!content || content.querySelector("[autofocus]")) {
    return
  }

  let target = null
  const mark = (element) => {
    target?.removeAttribute("autofocus")
    target = element
    target?.setAttribute("autofocus", "")
  }

  mark(content.contains(document.activeElement) ? document.activeElement : content.querySelector(textFieldSelector))
  content.addEventListener("focusin", (event) => mark(event.target))
}
</script>

<template>
  <Dialog
    ref="dialog"
    v-model:visible="isVisible"
    :closable="showHeaderCloseButton"
    :modal="true"
    class="p-fluid"
    @show="markInitialFocus"
  >
    <template #header>
      <div class="text-start">
        <BaseIcon
          v-if="headerIcon"
          :icon="headerIcon"
          class="me-2"
        />
        <span class="font-semibold">{{ title }}</span>
      </div>
    </template>
    <slot></slot>
    <template #footer>
      <BaseButton
        v-if="showCloseButton"
        :icon="closeIcon"
        :label="innerCloseLabel"
        :type="closeType"
        @click="isVisible = false"
      />
      <slot name="footer"></slot>
    </template>
  </Dialog>
</template>
