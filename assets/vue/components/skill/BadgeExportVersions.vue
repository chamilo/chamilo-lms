<template>
  <div
    class="flex flex-wrap items-center gap-2 text-sm"
    data-testid="badge-export-versions"
  >
    <button
      v-if="links.requestV3 && !requested"
      type="button"
      class="btn btn--primary"
      :disabled="busy"
      @click="requestCredential"
    >
      {{ t("Request issuance") }} · v3
    </button>
    <p
      v-else-if="pending"
      class="text-sm"
      role="status"
    >
      {{ t("Issuance requested. Refresh this page when processing is complete.") }}
    </p>
    <p
      v-if="error"
      class="text-sm text-danger"
      role="alert"
    >
      {{ error }}
    </p>
    <a
      v-if="primary"
      :href="links[primary]"
      class="btn btn--primary"
      download
      referrerpolicy="no-referrer"
    >
      {{ t("Download badge") }} · {{ primary }}
    </a>
    <a
      v-for="version in alternatives"
      :key="version"
      :href="links[version]"
      :title="`${t('Download badge')} · ${version}`"
      class="inline-flex rounded border border-gray-20 px-2 py-1 text-xs hover:bg-gray-15"
      download
      referrerpolicy="no-referrer"
    >
      {{ version }}
    </a>
    <a
      v-if="links.jwt"
      :href="links.jwt"
      class="text-xs underline"
      download
      referrerpolicy="no-referrer"
    >
      {{ t("Download") }} OB3 JWT
    </a>
  </div>
</template>

<script setup>
import { computed, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useConfirmation } from "../../composables/useConfirmation"

const props = defineProps({
  links: { type: Object, required: true },
})
const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const busy = ref(false)
const requested = ref(false)
const error = ref("")
const pending = computed(() => Boolean(props.links.pendingV3 || (requested.value && !props.links.v3)))
const primary = computed(() => {
  if (props.links.v3) return "v3"
  if (props.links.requestV3 || pending.value) return ""
  return props.links.v2 ? "v2" : props.links.v1 ? "v1" : ""
})

function requestCredential() {
  requireConfirmation({
    title: t("Request issuance"),
    message: t(
      "I agree to publish the achievement metadata and issue a credential containing a salted hash of my email address.",
    ),
    accept: async () => {
      if (busy.value || !props.links.requestV3) return
      busy.value = true
      error.value = ""
      try {
        const response = await fetch(props.links.requestV3, {
          method: "POST",
          credentials: "same-origin",
          redirect: "error",
          headers: { Accept: "application/json" },
          body: new URLSearchParams({ confirmed: "1" }),
        })
        if (response.status !== 202) throw new Error("Issuance request unavailable")
        requested.value = true
      } catch {
        error.value = t("The operation could not be queued. Refresh and review the request.")
      } finally {
        busy.value = false
      }
    },
  })
}
const alternatives = computed(() => ["v2", "v1"].filter((version) => props.links[version] && version !== primary.value))
</script>
