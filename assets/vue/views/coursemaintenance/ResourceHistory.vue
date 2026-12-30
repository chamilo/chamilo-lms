<template>
  <div class="space-y-4">
    <p class="text-body-2 text-gray-90">
      {{
        t(
          "Resources with changes to their title or content. Only the text is kept: dates, settings and the work of the learners are not included.",
        )
      }}
    </p>
    <ResourceHistoryTable
      :context="context"
      all-groups
      show-tool
    />
  </div>
</template>

<script setup>
import { useI18n } from "vue-i18n"
import ResourceHistoryTable from "../../components/resourcehistory/ResourceHistoryTable.vue"
import { getCourseContext } from "../../utils/courseContext"

const { t } = useI18n()
const { cid, sid } = getCourseContext()
const context = { cid, sid, gid: 0 }
</script>
