<template>
  <div class="space-y-3">
    <p class="text-sm text-gray-70">{{ t("Choose a group, then select words. Select a marked word again to clear it.") }}</p>
    <p class="text-sm text-gray-70">{{ t("Correctly marked words earn points. Incorrectly marked distractors deduct points, down to zero.") }}</p>
    <div class="flex flex-wrap gap-2" role="group" :aria-label="t('Word groups')">
      <button
        v-for="(group, index) in groups"
        :key="group.id"
        type="button"
        class="rounded border-2 px-3 py-2 text-sm font-medium text-gray-90 focus-visible:outline focus-visible:outline-2"
        :class="activeGroup === group.id ? 'bg-gray-20' : 'bg-white'"
        :style="{ borderColor: colors[index % colors.length] }"
        :aria-pressed="activeGroup === group.id"
        :disabled="disabled"
        :data-word-group="group.id"
        @click="activeGroup = group.id"
      >
        {{ group.label }}
      </button>
      <button
        type="button"
        class="rounded border border-gray-30 px-3 py-2 text-sm"
        :class="activeGroup === 0 ? 'bg-gray-20' : 'bg-white'"
        :aria-pressed="activeGroup === 0"
        :disabled="disabled"
        data-word-group="0"
        @click="activeGroup = 0"
      >
        {{ t("Not marked") }}
      </button>
    </div>
    <div class="flex flex-wrap items-baseline gap-x-1 gap-y-3 rounded border border-gray-25 bg-white p-4" dir="auto">
      <button
        v-for="word in words"
        :key="word.id"
        type="button"
        class="max-w-full break-words rounded border-b-2 px-1 py-1 text-start text-base focus-visible:outline focus-visible:outline-2"
        :style="{ borderColor: wordGroup(word.id) ? colorFor(wordGroup(word.id).id) : 'transparent' }"
        :aria-label="`${word.text} — ${wordGroup(word.id)?.label || t('Not marked')}`"
        :aria-pressed="Boolean(wordGroup(word.id))"
        :disabled="disabled"
        :data-word-id="word.id"
        @click="toggleWord(word.id)"
      >
        {{ word.text }}
        <span
          v-if="wordGroup(word.id)"
          class="block text-xs text-gray-70"
        >{{ wordGroup(word.id).label }}</span>
      </button>
    </div>
  </div>
</template>

<script setup>
import { ref, watch } from "vue"
import { useI18n } from "vue-i18n"

const { t } = useI18n()
const props = defineProps({
  modelValue: { type: Object, default: () => ({}) },
  groups: { type: Array, default: () => [] },
  words: { type: Array, default: () => [] },
  disabled: { type: Boolean, default: false },
})
const emit = defineEmits(["update:modelValue"])
const colors = ["#1d4ed8", "#047857", "#b45309", "#7e22ce", "#be123c", "#0e7490", "#4d7c0f", "#9a3412"]
const activeGroup = ref(null)

watch(() => props.groups, (groups) => {
  if (activeGroup.value === null || (activeGroup.value !== 0 && !groups.some((group) => group.id === activeGroup.value))) {
    activeGroup.value = groups[0]?.id || 0
  }
}, { immediate: true })

function wordGroup(id) {
  return props.groups.find((group) => Number(group.id) === Number(props.modelValue[id]))
}

function colorFor(id) {
  const index = props.groups.findIndex((group) => group.id === id)
  return colors[Math.max(0, index) % colors.length]
}

function toggleWord(id) {
  if (props.disabled) return
  const next = { ...props.modelValue }
  if (!activeGroup.value || Number(next[id]) === Number(activeGroup.value)) {
    delete next[id]
  } else {
    next[id] = activeGroup.value
  }
  emit("update:modelValue", next)
}
</script>
