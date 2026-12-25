<template>
  <SectionHeader :title="nodeId && title ? `${t('Version history')}: ${title}` : t('Version history')">
    <BaseButton
      :label="t('Back')"
      icon="back"
      only-icon
      type="tertiary-alternative-text"
      @click="goBack"
    />
  </SectionHeader>

  <p class="mb-4 text-body-2 text-gray-90">
    {{ t("Only HTML documents keep versions, from their first change on.") }}
  </p>

  <ResourceVersions
    v-if="nodeId"
    :context="context"
    :node-id="nodeId"
    @loaded="title = $event.title"
  />
  <ResourceHistoryTable
    v-else
    :context="context"
    tool="document"
  />
</template>

<script setup>
import { computed, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import ResourceHistoryTable from "../../components/resourcehistory/ResourceHistoryTable.vue"
import ResourceVersions from "../../components/resourcehistory/ResourceVersions.vue"
import { getCourseContext } from "../../utils/courseContext"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()

const { cid, sid, gid } = getCourseContext()
const context = { cid, sid, gid }

/** Set when the page is opened from one document: only its versions are shown. */
const nodeId = computed(() => Number(route.query.resourceNodeId || 0))
const title = ref("")

function goBack() {
  router.push({ name: "DocumentsList", params: { node: route.params.node }, query: context })
}
</script>
