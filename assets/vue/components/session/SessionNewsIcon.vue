<template>
  <BaseIcon
    v-if="news"
    class="mx-1"
    :icon="news.updated ? 'certificate-selected' : 'certificate-not-selected'"
    size="small"
    :title="`${t('Since your latest visit')}: ${news.updated ? t('Learning path updated') : t('New')} - ${abbreviatedDatetime(news.date)}`"
  />
</template>

<script setup>
import { useI18n } from "vue-i18n"
import BaseIcon from "../basecomponents/BaseIcon.vue"
import { useFormatDate } from "../../composables/formatDate"

defineProps({
  // A learning path that is new, or changed, since the last visit: { updated, date }.
  news: { type: Object, required: false, default: null },
})

const { t } = useI18n()
const { abbreviatedDatetime } = useFormatDate()
</script>
