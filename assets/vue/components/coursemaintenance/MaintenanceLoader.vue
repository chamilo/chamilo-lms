<template>
  <div
    class="fixed inset-0 z-30 grid place-items-center bg-overlay"
    role="status"
  >
    <div class="flex items-center gap-3 rounded-lg bg-white px-4 py-3 shadow">
      <span class="h-4 w-4 animate-spin rounded-full border-2 border-primary border-t-transparent" />
      <span class="text-body-2 text-gray-90">{{ t("Please wait") }}</span>
    </div>
  </div>
</template>

<script setup>
import { useI18n } from "vue-i18n"

const { t } = useI18n()
</script>
