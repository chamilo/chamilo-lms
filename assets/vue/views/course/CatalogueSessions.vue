<template>
  <div class="catalogue-sessions">
    <SectionHeader
      :show-student-view-button="false"
      :title="$t('Sessions catalogue')"
    />
    <div class="flex flex-wrap justify-between items-center mb-6 gap-4">
      <div>
        <strong>{{ $t("Total number of sessions") }}:</strong>
        {{ sessions?.length || 0 }}<br />
        <strong>{{ $t("Matching sessions") }}:</strong>
        {{ filteredSessions.length }}
        <div
          v-if="filters['global'].value"
          class="text-xs text-gray-90 italic mt-1"
        >
          {{ $t("Searching by") }}: {{ activeSearchFields.join(", ") }}
        </div>
      </div>

      <div class="flex gap-3 items-start">
        <div
          v-if="activeSearchFields.length"
          class="w-64"
        >
          <BaseInputText
            id="catalogue-session-search"
            v-model="filters['global'].value"
            :label="$t('Search')"
            name="search"
          />
        </div>
        <BaseButton
          :label="$t('Clear filter results')"
          icon="clear-all"
          type="tertiary-alternative"
          @click="clearFilter()"
        />
      </div>
    </div>

    <div
      v-if="status"
      class="text-center text-gray-90 py-6"
    >
      {{ $t("Loading sessions. Please wait.") }}
    </div>

    <div
      v-else-if="!filteredSessions.length"
      class="text-center text-gray-90 py-6"
    >
      {{ $t("No session available") }}
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-6">
      <CatalogueSessionCard
        v-for="session in visibleSessions"
        :key="session.id"
        :session="session"
        @rate="onRatingChange"
        @requested="loadRequestStates"
        @subscribed="onSessionSubscribed"
      />
    </div>

    <div
      v-if="loadingMore"
      class="text-center text-gray-90 py-4"
    >
      {{ $t("Loading more sessions") }}
    </div>
  </div>
</template>
<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from "vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import { FilterMatchMode } from "@primevue/core/api"
import CatalogueSessionCard from "../../components/session/CatalogueSessionCard.vue"
import sessionSubscriptionService from "../../services/sessionSubscriptionService"
import { useSecurityStore } from "../../store/securityStore"
import * as userRelCourseVoteService from "../../services/userRelCourseVoteService"
import sessionService from "../../services/sessionService"
import sessionRelUserService from "../../services/sessionRelUserService"
import { useRouter } from "vue-router"
import { usePlatformConfig } from "../../store/platformConfig"

const router = useRouter()
const securityStore = useSecurityStore()

if (!securityStore.user?.id) {
  router.push({ name: "Login" })
  throw new Error("No active session. Redirecting to login.")
}

const currentUserId = securityStore.user.id
const urlId = window.access_url_id
const status = ref(false)
const sessions = ref([])
const filters = ref({ global: { value: null, matchMode: FilterMatchMode.CONTAINS } })
const rowsPerScroll = 9
const visibleCount = ref(rowsPerScroll)
const loadingMore = ref(false)
const platformConfigStore = usePlatformConfig()

const sessionCatalogSettings = computed(() => {
  const settings = platformConfigStore.getSetting("catalog.session_catalog_settings") || {}
  return settings.sessions || {}
})

function isEnabled(field) {
  return sessionCatalogSettings.value?.[field] === true
}

const activeSearchFields = computed(() => {
  const list = []
  if (isEnabled("by_title")) list.push("title")
  if (isEnabled("by_tag")) list.push("tag")
  if (isEnabled("by_date")) list.push("start date")
  return list
})

const saveOrUpdateVote = async (session, value) => {
  try {
    const sessionId = session.id
    const allVotes = await userRelCourseVoteService.getUserVotes({
      userId: currentUserId,
      urlId,
    })

    const existingVote = allVotes.find(
      (v) =>
        v.session &&
        parseInt(v.session.split("/").pop()) === sessionId &&
        (v.course === null || v.course === undefined),
    )

    if (existingVote?.["@id"]) {
      const updated = await userRelCourseVoteService.updateVote({
        iri: existingVote["@id"],
        vote: value,
        sessionId,
        urlId,
      })
      session.userVote = { ...existingVote, vote: updated.vote }
    } else {
      session.userVote = await userRelCourseVoteService.saveVote({
        courseIri: null,
        userId: currentUserId,
        vote: value,
        sessionId,
        urlId,
      })
    }
  } catch (e) {
    console.error("Error saving/updating vote:", e)
  }
}

const onRatingChange = ({ value, session }) => {
  if (value > 0) {
    saveOrUpdateVote(session, value)
  }
}

const onSessionSubscribed = (sessionId) => {
  const session = sessions.value.find((s) => s.id === sessionId)
  if (session) {
    session.isSubscribed = true
  }
}

// Only the sessions that have to be requested get a state; the others keep direct subscription.
const loadRequestStates = async () => {
  if ("true" !== platformConfigStore.getSetting("workflows.session_subscription_requests_enabled")) {
    return
  }

  const states = await sessionSubscriptionService.getStates(sessions.value.map((s) => s.id))
  sessions.value.forEach((session) => (session.requestState = states[session.id] ?? null))
}

const load = async () => {
  status.value = true
  try {
    const data = await sessionService.getCatalogueList()
    sessions.value = data.map((s) => ({
      ...s,
      userVote: null,
      requestState: null,
    }))
    await loadRequestStates()

    const votes = await userRelCourseVoteService.getUserVotes({
      userId: currentUserId,
      urlId,
    })

    for (const vote of votes) {
      const sessionId = vote.session?.id ?? parseInt(vote.session?.split("/")?.pop())
      const session = sessions.value.find((s) => s.id === sessionId)
      if (session) {
        session.userVote = vote
      }
    }

    const { items: sessionSubs } = await sessionRelUserService.findAll({ user: currentUserId })

    for (const sub of sessionSubs) {
      const sessionId = sub.session?.id ?? parseInt(sub.session?.split("/")?.pop())
      const session = sessions.value.find((s) => s.id === sessionId)
      if (session) {
        session.isSubscribed = true
      }
    }
  } catch (error) {
    console.log(error)
  } finally {
    status.value = false
  }
}

onMounted(() => {
  window.addEventListener("scroll", handleScroll)
  load()
})

onUnmounted(() => {
  window.removeEventListener("scroll", handleScroll)
})

const clearFilter = () => {
  filters.value.global.value = null
  visibleCount.value = rowsPerScroll
}

const filteredSessions = computed(() => {
  const keyword = filters.value.global.value?.toLowerCase()
  if (!keyword) return sessions.value
  return sessions.value.filter((session) => {
    const terms = []

    if (isEnabled("by_title") && session.title) {
      terms.push(session.title.toLowerCase())
    }

    if (isEnabled("by_tag") && session.tags?.length) {
      terms.push(...session.tags.map((tag) => tag.name?.toLowerCase()).filter(Boolean))
    }

    if (isEnabled("by_date") && session.startDate) {
      const start = new Date(session.startDate).toLocaleDateString().toLowerCase()
      terms.push(start)
    }

    return terms.some((t) => t.includes(keyword))
  })
})

const visibleSessions = computed(() => {
  return filteredSessions.value.slice(0, visibleCount.value)
})

const handleScroll = () => {
  if (loadingMore.value) return

  const threshold = 150
  const scrollTop = window.scrollY
  const viewportHeight = window.innerHeight
  const fullHeight = document.documentElement.scrollHeight

  if (scrollTop + viewportHeight + threshold >= fullHeight) {
    if (visibleCount.value < filteredSessions.value.length) {
      loadingMore.value = true
      setTimeout(() => {
        visibleCount.value += rowsPerScroll
        loadingMore.value = false
      }, 400)
    }
  }
}

watch(
  () => filters.value.global.value,
  () => {
    visibleCount.value = rowsPerScroll
  },
)
</script>
