<template>
  <div>
    <p class="mb-4 text-caption text-gray-90">
      {{ t("Public files of this site, managed by its administrators. Anyone who knows their address can open them.") }}
    </p>

    <div
      v-if="isLoading"
      class="h-40 animate-pulse rounded-2xl bg-gray-15"
    />

    <p
      v-else-if="!items.length"
      class="text-gray-90"
    >
      {{ t("No common file yet") }}
    </p>

    <ul
      v-else
      class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4"
    >
      <li
        v-for="item in items"
        :key="item.id"
      >
        <button
          :title="item.title"
          class="common-file flex w-full flex-col items-center gap-2 rounded-xl border border-gray-25 p-3 text-center hover:border-primary hover:bg-support-1"
          type="button"
          @click="pick(item)"
        >
          <img
            v-if="item.isImage"
            :alt="item.title"
            :src="item.url"
            class="h-24 w-full object-contain"
          />
          <BaseIcon
            v-else
            class="ch-tool-icon"
            icon="file-generic"
            size="big"
          />
          <span class="w-full truncate text-body-2 text-gray-90">{{ item.title }}</span>
        </button>
      </li>
    </ul>
  </div>
</template>

<script setup>
import { inject, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import BaseIcon from "../basecomponents/BaseIcon.vue"
import commonFileService from "../../services/commonFileService"
import { useNotification } from "../../composables/notification"

const { t } = useI18n()
const notification = useNotification()
const pickerContext = inject("chamiloTinyPickerContext", null)

const isLoading = ref(true)
const items = ref([])

function pick(item) {
  pickerContext?.pick(new URL(item.url, window.location.origin).href)
}

onMounted(async () => {
  try {
    const type = "images" === pickerContext?.pickerType?.value ? "images" : ""
    items.value = (await commonFileService.listForPicker(type)).items
  } catch (e) {
    notification.showErrorNotification(e)
  } finally {
    isLoading.value = false
  }
})
</script>
