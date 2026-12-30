<template>
  <section
    class="space-y-4"
    data-testid="learner-message-tracking"
  >
    <SectionHeader
      class="section-header--plain"
      size="3"
      icon="email-outline"
      :title="t('Message tracking')"
      :show-student-view-button="false"
    />
    <BaseTable
      v-model:rows="rows"
      :values="contacts"
      :total-items="contacts.length"
      :text-for-empty="t('No results found')"
    >
      <Column :header="t('User')">
        <template #body="{ data }">
          <BaseAppLink
            :to="{ name: 'GlobalReportingLearnerConversation', params: { userId, contactId: data.id }, query }"
            class="text-primary hover:underline"
          >
            {{ data.fullName }}
          </BaseAppLink>
        </template>
      </Column>
    </BaseTable>
  </section>
</template>

<script setup>
import { ref } from "vue"
import { useI18n } from "vue-i18n"
import Column from "primevue/column"
import BaseAppLink from "../../components/basecomponents/BaseAppLink.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"

// The people a learner exchanged messages with, on the learner reports when message.allow_user_message_tracking is on.
defineProps({
  userId: { type: Number, required: true },
  contacts: { type: Array, required: true },
  query: { type: Object, default: () => ({}) },
})

const { t } = useI18n()
const rows = ref(20)
</script>
