<template>
  <div class="rounded border border-gray-25 bg-white p-6">
    <h1 class="mb-4 text-2xl font-semibold">{{ t("Registration") }}</h1>

    <!-- Approval / e-mail confirmation: the account is not active yet, nobody is logged in -->
    <template v-if="'created' !== outcome.status">
      <BaseMessage
        class="mb-4"
        type="info"
        >{{ outcome.message }}</BaseMessage
      >
      <BaseButton
        :label="t('Sign in')"
        icon="account-key"
        type="primary"
        :route="{ name: 'Login' }"
      />
    </template>

    <template v-else-if="after">
      <p class="mb-2 font-semibold">{{ after.greeting }}</p>
      <p class="mb-2">{{ after.settingsRegistered }}</p>
      <p
        v-if="after.emailSent"
        class="mb-2"
      >
        {{ after.emailSent }}
      </p>
      <p
        v-if="after.diagnosticUrl"
        class="mb-2"
      >
        {{ after.diagnosticText.replace("%s", "") }}
        <a
          :href="after.diagnosticUrl"
          rel="noopener"
          >{{ after.diagnosticUrl }}</a
        >
      </p>
      <p
        v-if="after.message"
        class="mb-4"
      >
        {{ after.message }}
      </p>

      <div class="flex gap-2">
        <BaseButton
          v-if="after.primary"
          :label="after.primary.label"
          :to-url="after.primary.url"
          type="success"
        />
        <BaseButton
          v-if="after.secondary"
          :label="after.secondary.label"
          :to-url="after.secondary.url"
          type="tertiary-alternative"
        />
      </div>
    </template>
  </div>
</template>

<script setup>
import { computed } from "vue"
import { useI18n } from "vue-i18n"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseMessage from "../basecomponents/BaseMessage.vue"

const props = defineProps({
  outcome: {
    type: Object,
    required: true,
  },
})

const { t } = useI18n()
const after = computed(() => props.outcome.after)
</script>
