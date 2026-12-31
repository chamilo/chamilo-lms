<template>
  <div class="p-4 social-groups">
    <SectionHeader :title="t('Social groups')">
      <BaseButton
        v-if="canCreateGroup"
        type="success"
        icon="plus"
        :label="$t('Create group')"
        @click="showCreateGroupDialog = true"
      />
    </SectionHeader>
    <div
      class="tabs mb-4"
      role="tablist"
      :aria-label="t('Social groups')"
    >
      <button
        id="social-groups-tab-newest"
        role="tab"
        aria-controls="social-groups-panel-newest"
        :aria-selected="activeTab === 'Newest'"
        :tabindex="activeTab === 'Newest' ? 0 : -1"
        :class="['tab', { 'tab-active': activeTab === 'Newest' }]"
        @click="activeTab = 'Newest'"
        @keydown="onGroupTabKeydown"
      >
        {{ t("Newest") }}
      </button>
      <button
        id="social-groups-tab-popular"
        role="tab"
        aria-controls="social-groups-panel-popular"
        :aria-selected="activeTab === 'Popular'"
        :tabindex="activeTab === 'Popular' ? 0 : -1"
        :class="['tab', { 'tab-active': activeTab === 'Popular' }]"
        @click="activeTab = 'Popular'"
        @keydown="onGroupTabKeydown"
      >
        {{ t("Popular") }}
      </button>
      <button
        id="social-groups-tab-mine"
        role="tab"
        aria-controls="social-groups-panel-mine"
        :aria-selected="activeTab === 'My groups'"
        :tabindex="activeTab === 'My groups' ? 0 : -1"
        :class="['tab', { 'tab-active': activeTab === 'My groups' }]"
        @click="activeTab = 'My groups'"
        @keydown="onGroupTabKeydown"
      >
        {{ t("My groups") }}
      </button>
      <button
        id="social-groups-tab-search"
        role="tab"
        aria-controls="social-groups-panel-search"
        :aria-selected="activeTab === 'Search Groups'"
        :tabindex="activeTab === 'Search Groups' ? 0 : -1"
        :class="['tab', { 'tab-active': activeTab === 'Search Groups' }]"
        @click="activeTab = 'Search Groups'"
        @keydown="onGroupTabKeydown"
      >
        {{ t("Search groups") }}
      </button>
    </div>
    <div
      v-show="activeTab === 'Newest'"
      id="social-groups-panel-newest"
      role="tabpanel"
      aria-labelledby="social-groups-tab-newest"
      tabindex="0"
    >
      <div class="group-list">
        <GroupListItem
          v-for="group in newestGroups"
          :key="group.id"
          :group="group"
        />
      </div>
    </div>
    <div
      v-show="activeTab === 'Popular'"
      id="social-groups-panel-popular"
      role="tabpanel"
      aria-labelledby="social-groups-tab-popular"
      tabindex="0"
    >
      <div class="group-list">
        <GroupListItem
          v-for="group in popularGroups"
          :key="group.id"
          :group="group"
        />
      </div>
    </div>
    <div
      v-show="activeTab === 'My groups'"
      id="social-groups-panel-mine"
      role="tabpanel"
      aria-labelledby="social-groups-tab-mine"
      tabindex="0"
    >
      <div class="group-list">
        <GroupListItem
          v-for="group in myGroups"
          :key="group.id"
          :group="group"
        />
      </div>
    </div>
    <div
      v-show="activeTab === 'Search Groups'"
      id="social-groups-panel-search"
      role="tabpanel"
      aria-labelledby="social-groups-tab-search"
      tabindex="0"
    >
      <GroupSearch />
    </div>
  </div>

  <GroupFormDialog
    v-if="canCreateGroup"
    v-model:visible="showCreateGroupDialog"
    @saved="onGroupCreated"
  />
</template>

<script setup>
import { computed, onMounted, ref } from "vue"
import { useRoute, useRouter } from "vue-router"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useI18n } from "vue-i18n"
import usergroupService from "../../services/usergroupService"
import GroupFormDialog from "../../components/usergroup/GroupFormDialog.vue"
import GroupListItem from "../../components/usergroup/GroupListItem.vue"
import GroupSearch from "../../components/usergroup/GroupSearch.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import { useNotification } from "../../composables/notification"
import { usePlatformConfig } from "../../store/platformConfig"
import { useSecurityStore } from "../../store/securityStore"

defineOptions({ name: "SocialGroupList" })

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const platformConfig = usePlatformConfig()
const securityStore = useSecurityStore()
const { showSuccessNotification } = useNotification()
// The other users only create groups when the platform lets them.
const canCreateGroup = computed(
  () =>
    securityStore.isAdmin || "true" === platformConfig.getSetting("social.allow_students_to_create_groups_in_social"),
)
const newestGroups = ref([])
const popularGroups = ref([])
const myGroups = ref([])
// The old addresses of the lists of groups say which one to open.
const activeTab = ref({ popular: "Popular", mine: "My groups", search: "Search Groups" }[route.query.tab] ?? "Newest")

const onGroupTabKeydown = (event) => {
  const { key } = event
  if (!["ArrowRight", "ArrowLeft", "Home", "End"].includes(key)) {
    return
  }

  const tabs = Array.from(event.currentTarget.parentElement.querySelectorAll('[role="tab"]'))
  const currentIndex = tabs.indexOf(event.currentTarget)
  if (currentIndex === -1) {
    return
  }

  event.preventDefault()
  let nextIndex
  if (key === "Home") {
    nextIndex = 0
  } else if (key === "End") {
    nextIndex = tabs.length - 1
  } else {
    const direction = key === "ArrowRight" ? 1 : -1
    nextIndex = (currentIndex + direction + tabs.length) % tabs.length
  }

  tabs[nextIndex].focus()
}

const showCreateGroupDialog = ref("1" === route.query.create)

async function onGroupCreated(id) {
  showSuccessNotification(t("Group added"))
  await router.push({ name: "UserGroupShow", params: { group_id: id } })
}

onMounted(() => {
  usergroupService.listNewest().then((newest) => (newestGroups.value = newest))
  usergroupService.listPopular().then((popular) => (popularGroups.value = popular))
  usergroupService.listMine().then((mine) => (myGroups.value = mine))
})
</script>
