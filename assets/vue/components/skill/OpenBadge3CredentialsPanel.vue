<template>
  <section
    v-if="showPanel || errorMessage"
    class="space-y-3 rounded-xl border border-gray-20 bg-white p-4"
    :aria-busy="isLoading"
    data-testid="open-badge3-credentials"
  >
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h2 class="text-lg font-semibold text-gray-90">{{ t("Open Badges 3.0") }}</h2>
      <BaseButton
        :label="t('Refresh')"
        :disabled="isLoading"
        icon="refresh"
        only-icon
        size="small"
        type="primary-text"
        @click="load(page)"
      />
    </div>
    <p
      v-if="errorMessage"
      class="text-sm text-danger"
      role="alert"
    >
      {{ errorMessage }}
    </p>
    <p
      v-else-if="isLoading"
      class="text-sm"
      role="status"
    >
      {{ t("Loading...") }}
    </p>
    <template v-else-if="data?.available">
      <p class="text-sm text-gray-90">{{ data.issuerName }}</p>
      <p class="text-sm">{{ t("Issuer status only. Independent verification is required.") }}</p>
      <p
        v-if="!visibleItems.length"
        class="text-sm text-gray-50"
      >
        {{ t("No results found") }}
      </p>
      <article
        v-for="item in visibleItems"
        :key="item.token"
        class="space-y-2 rounded-lg border border-gray-20 p-3"
        data-testid="open-badge3-credential"
      >
        <div class="flex items-start gap-2">
          <img
            :src="item.imageUrl"
            alt=""
            class="h-8 w-8 shrink-0 object-contain"
            loading="lazy"
            referrerpolicy="no-referrer"
          />
          <div class="min-w-0 flex-1 space-y-1">
            <h3 class="break-words text-body-2 font-semibold leading-snug text-gray-90">{{ item.title }}</h3>
            <p class="text-sm">
              {{ t("Issued") }}: <time :datetime="item.issuedAt">{{ formatDate(item.issuedAt) }}</time>
            </p>
            <span
              class="inline-block rounded-full px-2 py-1 text-xs font-medium"
              :class="item.status === 'revoked' ? 'bg-danger/10 text-danger' : 'bg-gray-15 text-gray-90'"
              :data-testid="`ob3-status-${item.status}`"
            >
              {{ statusLabel(item.status) }}
            </span>
            <p
              v-if="item.revokedAt"
              class="text-sm"
            >
              {{ t("Revoked") }}: <time :datetime="item.revokedAt">{{ formatDate(item.revokedAt) }}</time>
            </p>
          </div>
        </div>
        <BadgeExportVersions :links="{ ...item.legacyLinks, v3: item.pngUrl, jwt: item.jwtUrl }" />
      </article>
      <div
        v-if="page > 1 || data.hasMore"
        class="flex flex-wrap items-center justify-between gap-2"
      >
        <BaseButton
          :label="t('Previous')"
          :disabled="page <= 1"
          icon="chevron-left"
          type="secondary-text"
          size="small"
          @click="load(page - 1)"
        />
        <span class="text-sm">{{ t("Page") }} {{ page }}</span>
        <BaseButton
          :label="t('Next')"
          :disabled="!data.hasMore"
          icon="chevron-right"
          type="secondary-text"
          size="small"
          @click="load(page + 1)"
        />
      </div>
    </template>
  </section>
</template>

<script setup>
import { computed, onBeforeUnmount, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import BaseButton from "../basecomponents/BaseButton.vue"
import BadgeExportVersions from "./BadgeExportVersions.vue"
import { useSecurityStore } from "../../store/securityStore"

const props = defineProps({
  ownerId: { type: Number, required: true },
  courseId: { type: Number, default: 0 },
  sessionId: { type: Number, default: 0 },
  excludeAssignmentIds: { type: Array, default: () => [] },
})
const { t, locale } = useI18n()
const securityStore = useSecurityStore()
const data = ref(null)
const visible = ref(false)
const isLoading = ref(false)
const errorMessage = ref("")
const page = ref(1)
let request = null
const visibleItems = computed(() =>
  (data.value?.items || []).filter((item) => !props.excludeAssignmentIds.includes(item.assignmentId)),
)
const showPanel = computed(
  () =>
    visible.value &&
    (!props.excludeAssignmentIds.length ||
      isLoading.value ||
      visibleItems.value.length ||
      page.value > 1 ||
      data.value?.hasMore),
)

function statusLabel(status) {
  if (status === "revoked") return t("Revoked")
  if (status === "not_revoked") return t("Not revoked")
  return t("Status unavailable")
}

function formatDate(value) {
  const date = new Date(value)
  if (!value || Number.isNaN(date.getTime())) return "-"
  return new Intl.DateTimeFormat(locale.value.replaceAll("_", "-"), {
    dateStyle: "medium",
    timeStyle: "short",
  }).format(date)
}

async function load(nextPage = 1) {
  request?.abort()
  request = null
  data.value = null
  errorMessage.value = ""
  isLoading.value = false
  page.value = nextPage
  if (!props.ownerId || Number(securityStore.user?.id) !== props.ownerId) return

  const current = new AbortController()
  request = current
  isLoading.value = true
  const params = new URLSearchParams({
    page: String(nextPage),
    courseId: String(props.courseId),
    sessionId: String(props.sessionId),
  })
  try {
    const response = await fetch(`/open-badges/credentials?${params}`, {
      credentials: "same-origin",
      cache: "no-store",
      redirect: "error",
      signal: current.signal,
      headers: { Accept: "application/json" },
    })
    if (response.status === 404) {
      if (request === current) visible.value = false
      return
    }
    if (!response.ok) throw new Error("Unable to retrieve Open Badges 3.0 credentials")
    const result = await response.json()
    if (request === current && !current.signal.aborted) {
      data.value = result
      visible.value = result.available === true
    }
  } catch {
    if (request === current && !current.signal.aborted) {
      errorMessage.value = t("No data available")
    }
  } finally {
    if (request === current) isLoading.value = false
  }
}

watch(
  () => [props.ownerId, props.courseId, props.sessionId, securityStore.user?.id],
  () => {
    visible.value = false
    load(1)
  },
  { immediate: true, flush: "sync" },
)
onBeforeUnmount(() => request?.abort())
</script>
