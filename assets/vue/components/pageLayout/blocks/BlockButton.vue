<template>
  <div class="p-4">
    <BaseButton
      :label="block?.label || 'Click me'"
      type="primary"
      @click="handleClick"
    />
  </div>
</template>

<script setup>
import BaseButton from "../../basecomponents/BaseButton.vue"
import { useRouter } from "vue-router"
import { useNotification } from "../../../composables/notification"

const props = defineProps({
  block: Object,
})

const router = useRouter()
const { showWarningNotification } = useNotification()

function handleClick() {
  if (props.block?.url) {
    router.push(props.block.url)
  } else {
    showWarningNotification("No URL specified.")
  }
}
</script>
