<template>
  <Accordion
    v-model:value="openPanels"
    :multiple="multiple"
    class="base-accordion"
    collapse-icon="mdi mdi-chevron-up"
    expand-icon="mdi mdi-chevron-down"
  >
    <AccordionPanel
      v-for="panel in panels"
      :key="panel.value"
      :value="panel.value"
      :data-testid="panel.testid"
    >
      <AccordionHeader>{{ panel.title }}</AccordionHeader>
      <AccordionContent>
        <slot :name="panel.value" />
      </AccordionContent>
    </AccordionPanel>
  </Accordion>
</template>

<script setup>
import Accordion from "primevue/accordion"
import AccordionContent from "primevue/accordioncontent"
import AccordionHeader from "primevue/accordionheader"
import AccordionPanel from "primevue/accordionpanel"

defineProps({
  // One entry per panel: { value, title, testid? }. The content goes in the slot named after value.
  panels: { type: Array, required: true },
  // Lets several panels stay open at the same time.
  multiple: { type: Boolean, default: false },
})

// The value of the open panel, or an array of values with multiple.
const openPanels = defineModel({ type: [String, Array], default: null })
</script>
