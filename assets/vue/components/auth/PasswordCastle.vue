<template>
  <!-- Decorative: the configured password policy is still enforced by the server. Needs <canvas>. -->
  <div
    v-if="supported"
    ref="root"
    :data-policy="JSON.stringify(policy)"
    :data-stage-labels="JSON.stringify(stageLabels)"
    :data-target="target"
    :data-visual-suffix="t('Visual guide only')"
    :data-stolen-label="t('Treasure stolen')"
    :data-blocked-label="t('Attack blocked')"
    class="ch-password-castle"
    data-password-castle
  >
    <canvas
      aria-hidden="true"
      class="ch-password-castle__scene"
      height="420"
      width="900"
    ></canvas>
    <output
      aria-live="polite"
      class="ch-password-castle__status"
      data-castle-status
      role="status"
    ></output>
    <p class="ch-password-castle__hint">
      {{ t("Illustration only. The configured password policy is enforced by the existing form validation.") }}
    </p>
  </div>
</template>

<script setup>
import { onMounted } from "vue"
import { useI18n } from "vue-i18n"

defineProps({
  // { length, lowercase, uppercase, numeric, specials }: the platform's minimums
  policy: {
    type: Object,
    required: true,
  },
  // CSS selector of the password input the illustration follows
  target: {
    type: String,
    required: true,
  },
})

const { t } = useI18n()

const BASE = "/main/inc/lib/javascript/password-checker/password-castle"
const supported = !!document.createElement("canvas").getContext
const stageLabels = [t("Unprotected"), t("Fence"), t("Palisade"), t("Stone walls"), t("Castle"), t("Fortified castle")]

onMounted(() => {
  if (!supported) {
    return
  }

  if (!document.querySelector(`link[href="${BASE}.css"]`)) {
    const css = document.createElement("link")
    css.rel = "stylesheet"
    css.href = `${BASE}.css`
    document.head.appendChild(css)
  }

  // The script mounts every [data-password-castle] present when it runs (and skips the ones already mounted),
  // so a fresh <script> element per mount also covers coming back to this page inside the SPA.
  const script = document.createElement("script")
  script.src = `${BASE}.js`
  script.async = true
  document.body.appendChild(script)
})
</script>
