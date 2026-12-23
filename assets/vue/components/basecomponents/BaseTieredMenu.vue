<template>
  <TieredMenu
    :id="id"
    ref="menu"
    :model="model"
    popup
  />
</template>

<script setup>
import TieredMenu from "primevue/tieredmenu"
import { ref } from "vue"

defineProps({
  id: {
    type: String,
    required: true,
  },
  /** PrimeVue menu items. An item with "items" opens a submenu. */
  model: {
    type: Array,
    required: true,
  },
})

const menu = ref(null)

const toggle = (event) => {
  menu.value.toggle(event)
}

defineExpose({
  toggle,
})
</script>
