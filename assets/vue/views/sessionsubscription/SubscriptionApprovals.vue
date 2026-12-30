<template>
  <SectionHeader
    :title="t('Requests to approve')"
    :show-student-view-button="false"
  />
  <SubscriptionRequestList list="approvals" />
</template>

<script setup>
import { useI18n } from "vue-i18n"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import SubscriptionRequestList from "../../components/sessionsubscription/SubscriptionRequestList.vue"

const { t } = useI18n()
</script>
