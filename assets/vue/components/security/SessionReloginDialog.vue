<template>
  <BaseDialog
    v-model:is-visible="isVisible"
    :dismissable-mask="false"
    :show-close-button="false"
    :style="{ width: '28rem', maxWidth: 'calc(100vw - 2rem)' }"
    :title="t('Sign in')"
    header-icon="lock"
  >
    <Message
      :closable="false"
      class="mb-4"
      severity="warn"
    >
      {{ sessionLostMessage() }}
    </Message>

    <Login embedded />
  </BaseDialog>
</template>

<script setup>
import { ref } from "vue"
import { useI18n } from "vue-i18n"
import Message from "primevue/message"
import BaseDialog from "../basecomponents/BaseDialog.vue"
import Login from "../Login.vue"
import { sessionLostMessage } from "../../composables/sessionNotice"

/**
 * Lets a user whose server session died sign back in without leaving the page.
 *
 * Mounted by App.vue only while securityStore.sessionLost is set (and unmounted when a successful in-place
 * login clears it). The login itself is the regular one (useLogin with inPlace): same endpoint, captcha, 2FA
 * and rate limits. Closing the dialog changes nothing else: the next navigation to a protected route still
 * ends on /login.
 */
const { t } = useI18n()
const isVisible = ref(true)
</script>
