<script setup>
import { ref, computed } from "vue"
import { useI18n } from "vue-i18n"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseInputText from "../basecomponents/BaseInputText.vue"

const { t } = useI18n()

const props = defineProps({
  available: { type: Array, required: true }, // [{ id, label }]
  assigned: { type: Array, required: true }, // [{ id, label }]
  availableTitle: { type: String, required: true },
  assignedTitle: { type: String, required: true },
  disabled: { type: Boolean, default: false },
})

const emit = defineEmits(["add", "remove", "add-all", "remove-all"])

const keyword = ref("")

const filteredAvailable = computed(() => {
  const kw = keyword.value.trim().toLowerCase()
  if (!kw) {
    return props.available
  }

  return props.available.filter((item) => item.label.toLowerCase().includes(kw))
})
</script>

<template>
  <div>
    <div class="max-w-xs">
      <BaseInputText
        id="access-url-dual-list-search"
        v-model="keyword"
        :label="t('Search')"
        name="keyword"
      />
    </div>

    <div class="flex flex-col items-start gap-6 md:flex-row">
      <div class="flex min-w-0 flex-1 flex-col gap-2">
        <div class="font-semibold text-gray-90">{{ availableTitle }}</div>
        <ul class="h-80 divide-y divide-gray-25 overflow-y-auto rounded border border-gray-25 bg-white">
          <li
            v-for="item in filteredAvailable"
            :key="item.id"
            class="flex cursor-pointer items-center justify-between px-4 py-1 text-body-2 hover:bg-gray-15"
            @dblclick="!disabled && emit('add', item)"
          >
            <span>{{ item.label }}</span>
            <BaseButton
              :disabled="disabled"
              :label="t('Add')"
              icon="chevron-right"
              only-icon
              size="small"
              type="success-text"
              @click="emit('add', item)"
            />
          </li>
        </ul>
        <div class="text-caption text-gray-90">{{ filteredAvailable.length }}</div>
      </div>

      <div class="mt-8 flex flex-col items-center justify-center gap-4">
        <BaseButton
          :disabled="disabled"
          :label="t('Add all')"
          icon="chevron-double-right"
          only-icon
          type="success"
          @click="emit('add-all', filteredAvailable)"
        />
        <BaseButton
          :disabled="disabled"
          :label="t('Remove all')"
          icon="chevron-double-left"
          only-icon
          type="danger"
          @click="emit('remove-all')"
        />

        <slot name="actions" />
      </div>

      <div class="flex min-w-0 flex-1 flex-col gap-2">
        <div class="font-semibold text-gray-90">{{ assignedTitle }}</div>
        <ul class="h-80 divide-y divide-gray-25 overflow-y-auto rounded border border-gray-25 bg-white">
          <li
            v-for="item in assigned"
            :key="item.id"
            class="flex cursor-pointer items-center justify-between px-4 py-1 text-body-2 hover:bg-gray-15"
            @dblclick="!disabled && emit('remove', item)"
          >
            <BaseButton
              :disabled="disabled"
              :label="t('Remove')"
              icon="chevron-left"
              only-icon
              size="small"
              type="danger-text"
              @click="emit('remove', item)"
            />
            <span>{{ item.label }}</span>
          </li>
        </ul>
        <div class="text-caption text-gray-90">{{ assigned.length }}</div>
      </div>
    </div>
  </div>
</template>
