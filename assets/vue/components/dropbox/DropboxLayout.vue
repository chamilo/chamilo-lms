<template>
  <div>
    <SectionHeader :title="t('Dropbox')" />

    <BaseRouteTabs
      :selected-tab="selectedTab"
      :tabs="tabs"
      class="mb-4"
    />

    <section>
      <RouterView />
    </section>
  </div>
</template>

<script setup>
import SectionHeader from "../layout/SectionHeader.vue"
import BaseRouteTabs from "../basecomponents/BaseRouteTabs.vue"
import { computed } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"

const { t } = useI18n()
const route = useRoute()

const tabs = computed(() => [
  {
    title: t("Received"),
    to: { name: "DropboxListReceived", params: route.params, query: { ...route.query, tab: "received" } },
  },
  {
    title: t("Sent"),
    to: { name: "DropboxListSent", params: route.params, query: { ...route.query, tab: "sent" } },
  },
])

const selectedTab = computed(() => ["DropboxListReceived", "DropboxListSent"].indexOf(route.name))
</script>
