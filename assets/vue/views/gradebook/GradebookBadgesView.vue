<template>
  <section class="space-y-6">
    <div
      v-if="errorMessage"
      class="rounded-xl border border-danger/30 bg-danger/10 p-4 text-sm text-danger"
      role="alert"
    >
      {{ errorMessage }}
    </div>

    <div class="flex w-fit flex-wrap items-center gap-1 rounded-xl border border-gray-20 bg-white px-2 py-1 shadow-sm">
      <BaseButton
        :label="t('Back')"
        :route="backRoute"
        icon="back"
        only-icon
        size="normal"
        type="primary-text"
      />
    </div>

    <div class="rounded-xl border border-gray-20 bg-white p-4 shadow-sm">
      <h1 class="text-xl font-semibold text-gray-90">{{ t("Badges") }}</h1>
      <p class="mt-1 text-sm text-gray-600">{{ badges?.learner?.fullName || "-" }}</p>
    </div>

    <div
      v-if="isLoading"
      class="rounded-xl border border-gray-20 bg-white p-6 text-sm text-gray-600 shadow-sm"
    >
      {{ t("Loading...") }}
    </div>

    <div
      v-else
      class="rounded-xl border border-gray-20 bg-white p-6 shadow-sm"
    >
      <p class="mb-4 text-sm text-gray-600">
        {{ badges?.assertions?.length ? `${badges.assertions.length} ${t("Badges")}` : t("No results found") }}
      </p>
      <div
        v-if="badges?.exports?.length"
        class="mb-4 space-y-3"
      >
        <article
          v-for="item in badges.exports"
          :key="item.id"
          class="space-y-2 rounded-lg border border-gray-20 p-3"
        >
          <h2 class="font-semibold">{{ item.title }}</h2>
          <BadgeExportVersions :links="item.links" />
        </article>
      </div>
      <div
        v-else-if="badges?.assertions?.length"
        class="mb-4 space-y-2"
      >
        <a
          v-for="(assertion, index) in badges.assertions"
          :key="assertion"
          :href="assertion"
          target="_blank"
          rel="noopener noreferrer"
          class="block underline"
        >
          {{ t("Badge") }} {{ index + 1 }}
        </a>
      </div>
      <BaseButton
        v-if="badges?.assertions?.length"
        :disabled="isIssuing"
        :is-loading="isIssuing"
        :label="`${t('Export badges')} · v2`"
        icon="export"
        :type="badges?.exports?.length ? 'primary-text' : 'primary'"
        size="small"
        @click="issueBadges"
      />
    </div>
    <OpenBadge3CredentialsPanel
      v-if="showOpenBadge3Panel"
      :owner-id="Number(badges.learner.id)"
      :course-id="Number(badges.context.cid)"
      :session-id="Number(badges.context.sid)"
      :exclude-assignment-ids="listedAssignmentIds"
    />
  </section>
</template>

<script setup>
import { computed, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BadgeExportVersions from "../../components/skill/BadgeExportVersions.vue"
import OpenBadge3CredentialsPanel from "../../components/skill/OpenBadge3CredentialsPanel.vue"
import gradebookService from "../../services/gradebookService"
import { useSecurityStore } from "../../store/securityStore"

const { t } = useI18n()
const route = useRoute()
const securityStore = useSecurityStore()
const badges = ref(null)
const isLoading = ref(false)
const isIssuing = ref(false)
const errorMessage = ref("")

const showOpenBadge3Panel = computed(() => {
  const learnerId = Number(badges.value?.learner?.id || 0)
  return (
    !isLoading.value &&
    learnerId > 0 &&
    learnerId === Number(securityStore.user?.id) &&
    (!route.params.userId || learnerId === Number(route.params.userId)) &&
    Number(badges.value.context.cid) === Number(getQueryValue(route.query.cid)) &&
    Number(badges.value.context.sid) === Number(getQueryValue(route.query.sid) || 0)
  )
})

const listedAssignmentIds = computed(() =>
  (badges.value?.exports || []).filter((item) => item.links.v3).map((item) => item.id),
)

const backRoute = computed(() => {
  const userId = Number(route.params.userId || 0)
  if (userId > 0) {
    return { name: "GradebookLearnerReport", params: { node: route.params.node, userId }, query: { ...route.query } }
  }
  return { name: "GradebookList", params: { node: route.params.node }, query: { ...route.query } }
})

function getQueryValue(value) {
  return Array.isArray(value) ? value[0] : value
}

async function loadBadges() {
  isLoading.value = true
  errorMessage.value = ""
  try {
    badges.value = await gradebookService.getBadges({
      cid: getQueryValue(route.query.cid),
      sid: getQueryValue(route.query.sid),
      gid: getQueryValue(route.query.gid),
      node: route.params.node,
      userId: Number(route.params.userId || 0) || undefined,
    })
  } catch (error) {
    errorMessage.value =
      error?.response?.data?.detail || error?.response?.data?.["hydra:description"] || t("No data available")
  } finally {
    isLoading.value = false
  }
}

function loadExternalScript(url) {
  return new Promise((resolve, reject) => {
    const existing = Array.from(document.scripts).find((script) => script.dataset.gradebookOpenbadges === url)
    if (existing) {
      if (typeof window.OpenBadges?.issue_no_modal === "function") {
        resolve()
        return
      }
      // A previously failed script cannot emit another load event.
      existing.remove()
    }
    const script = document.createElement("script")
    script.src = url
    script.async = true
    script.dataset.gradebookOpenbadges = url
    script.addEventListener("load", resolve, { once: true })
    script.addEventListener(
      "error",
      () => {
        script.remove()
        reject(new Error("Badge backpack script could not be loaded"))
      },
      { once: true },
    )
    document.head.appendChild(script)
  })
}

async function downloadHostedAssertions() {
  const assertions = []
  for (const rawUrl of badges.value.assertions) {
    const url = new URL(rawUrl, window.location.href)
    const issueId = url.searchParams.get("issue")
    if (
      url.hostname !== window.location.hostname ||
      !url.pathname.endsWith("/main/skills/assertion.php") ||
      !/^[1-9]\d*$/.test(issueId || "")
    ) {
      throw new Error("Invalid badge assertion URL")
    }

    // Use the local origin even if the site's configured public URL has a different scheme.
    const response = await fetch(`${url.pathname}${url.search}`, {
      credentials: "same-origin",
      headers: { Accept: "application/json" },
    })
    if (!response.ok) {
      throw new Error("Unable to retrieve badge assertion")
    }
    const assertion = await response.json()
    if (assertion?.type !== "Assertion") {
      throw new Error("Invalid badge assertion")
    }
    assertions.push(assertion)
  }

  // Each array entry is a full Open Badges v2 Assertion, not a standardized batch credential.
  const blob = new Blob([JSON.stringify(assertions, null, 2)], { type: "application/json" })
  const downloadUrl = URL.createObjectURL(blob)
  const link = document.createElement("a")
  link.href = downloadUrl
  link.download = "openbadges-assertions.json"
  document.body.appendChild(link)
  link.click()
  link.remove()
  window.setTimeout(() => URL.revokeObjectURL(downloadUrl), 1000)
}

async function issueBadges() {
  if (!badges.value?.assertions?.length) {
    errorMessage.value = t("No data available")
    return
  }
  isIssuing.value = true
  errorMessage.value = ""
  try {
    if (badges.value.backpackScriptUrl) {
      try {
        await loadExternalScript(badges.value.backpackScriptUrl)
        if (typeof window.OpenBadges?.issue_no_modal !== "function") {
          throw new Error("OpenBadges issuer is unavailable")
        }
        window.OpenBadges.issue_no_modal(badges.value.assertions)
        return
      } catch (error) {
        console.warn("Badge backpack unavailable; exporting hosted assertions locally.", error)
      }
    }
    await downloadHostedAssertions()
  } catch (error) {
    errorMessage.value = error?.message || t("No data available")
  } finally {
    isIssuing.value = false
  }
}

onMounted(loadBadges)
</script>
