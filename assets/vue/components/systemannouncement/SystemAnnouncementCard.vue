<template>
  <BaseCard plain>
    <template #title>
      <div class="flex items-center">
        {{ announcement.title }}
        <BaseButton
          v-if="securityStore.isAdmin"
          :label="$t('Edit')"
          :route="{ name: 'AdminSystemAnnouncementEdit', params: { announcementId: announcement.id } }"
          class="ms-auto"
          icon="pencil"
          only-icon
          size="small"
          type="secondary-text"
        />
      </div>
    </template>

    <div
      dir="auto"
      v-html="announcement.content"
    />
  </BaseCard>
</template>

<script setup>
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseCard from "../basecomponents/BaseCard.vue"
import { useSecurityStore } from "../../store/securityStore"

const securityStore = useSecurityStore()

defineProps({
  announcement: {
    type: Object,
    required: true,
  },
})
</script>
