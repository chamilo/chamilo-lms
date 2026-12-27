<template>
  <div class="mx-auto flex w-full max-w-xl flex-col gap-4 p-4">
    <SectionHeader
      :title="t('Session subscription request')"
      :show-student-view-button="false"
    />
    <BaseMessage
      v-if="error"
      severity="error"
    >
      {{ error }}
    </BaseMessage>
    <template v-if="request">
      <p>
        <strong>{{ t("Learner") }}:</strong> {{ request.learner }}<br />
        <strong>{{ t("Session") }}:</strong> {{ request.session }}
      </p>
      <template v-if="STATUS.PENDING_BOSS === request.status">
        <BaseTextArea
          id="decision_reason"
          v-model="reason"
          name="decision_reason"
          :label="t('Reason')"
        />
        <div class="flex gap-4">
          <BaseButton
            :label="t('Approve')"
            name="approve_request"
            icon="confirm"
            type="success"
            :disabled="busy"
            @click="decide(true)"
          />
          <BaseButton
            :label="t('Reject')"
            name="reject_request"
            icon="close"
            type="danger"
            :disabled="busy"
            @click="decide(false)"
          />
        </div>
      </template>
      <BaseTag
        v-else
        :label="statusLabel(request.status, { forBoss: true })"
        :type="statusType(request.status)"
      />
    </template>
  </div>
</template>

<script setup>
import { onMounted, ref } from "vue"
import { useRoute } from "vue-router"
import { useI18n } from "vue-i18n"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import BaseTag from "../../components/basecomponents/BaseTag.vue"
import BaseTextArea from "../../components/basecomponents/BaseTextArea.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import sessionSubscriptionService, { STATUS } from "../../services/sessionSubscriptionService"
import { useSubscriptionRequestStatus } from "../../composables/useSubscriptionRequestStatus"

const { t } = useI18n()
const route = useRoute()
const { statusLabel, statusType, requestError } = useSubscriptionRequestStatus()

const request = ref(null)
const reason = ref("")
const error = ref("")
const busy = ref(false)

const link = () => ({
  id: route.params.id,
  params: { boss: route.query.boss, expires: route.query.expires, signature: route.query.signature },
})

async function load() {
  try {
    request.value = await sessionSubscriptionService.getByLink(link())
  } catch {
    error.value = t("This link is not valid or has expired.")
  }
}

async function decide(approve) {
  busy.value = true
  error.value = ""
  try {
    await sessionSubscriptionService.decideByLink(link(), approve, reason.value)
  } catch (exception) {
    error.value = requestError(exception)
  } finally {
    busy.value = false
    await load()
  }
}

onMounted(load)
</script>
