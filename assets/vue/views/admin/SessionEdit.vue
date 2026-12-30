<script setup>
import { computed, ref, watch } from "vue"
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import SessionAdd from "./SessionAdd.vue"
import SessionCatalogueAccess from "./SessionCatalogueAccess.vue"

const route = useRoute()
const router = useRouter()
const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const sessionId = computed(() => {
  const value = route.query.id_session
  return typeof value === "string" && /^\d+$/.test(value) && Number(value) > 0 && Number(value) <= 2147483647
    ? Number(value)
    : 0
})
const catalogue = computed(() => route.query.view === "catalogue_access")
const dirty = ref(false)
const busy = ref(false)
const overview = computed(() => ({ name: "AdminSessionOverview", query: { id_session: String(sessionId.value) } }))

function switchTab(showCatalogue) {
  if (busy.value || catalogue.value === showCatalogue) return
  const query = { id_session: String(sessionId.value) }
  if (showCatalogue) query.view = "catalogue_access"
  router.push({ name: "AdminSessionEdit", query })
}
function guard() {
  if (busy.value) return false
  if (!dirty.value) return true
  return new Promise((resolve) => {
    requireConfirmation({
      message: t("Discard unsaved selections?"),
      accept: () => resolve(true),
      reject: () => resolve(false),
    })
  })
}
onBeforeRouteLeave(guard)
onBeforeRouteUpdate((to, from) => {
  if (to.query.id_session === from.query.id_session && to.query.view === from.query.view) return true
  return guard()
})
watch([sessionId, catalogue], () => {
  dirty.value = false
  busy.value = false
})
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="t('Edit this session')"
      :show-student-view-button="false"
    >
      <BaseButton
        id="session-edit-back"
        :label="t('Session overview')"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
        size="small"
        :disabled="busy || !sessionId"
        @click="router.push(overview)"
      />
    </SectionHeader>
    <Message
      v-if="!sessionId"
      severity="error"
      :closable="false"
      >{{ t("Invalid selection.") }}</Message
    >
    <template v-else>
      <nav
        class="flex w-full flex-wrap gap-2 border-b border-gray-20 pb-2"
        :aria-label="t('Edit this session')"
      >
        <BaseButton
          id="session-edit-general-tab"
          :label="t('General')"
          icon="pencil"
          :type="catalogue ? 'tertiary-alternative' : 'primary'"
          :disabled="busy"
          :aria-current="catalogue ? undefined : 'page'"
          @click="switchTab(false)"
        />
        <BaseButton
          id="session-edit-catalogue-tab"
          :label="t('Catalogue access')"
          icon="pencil"
          :type="catalogue ? 'primary' : 'tertiary-alternative'"
          :disabled="busy"
          :aria-current="catalogue ? 'page' : undefined"
          @click="switchTab(true)"
        />
      </nav>
      <SessionCatalogueAccess
        v-if="catalogue"
        :key="`catalogue-${sessionId}`"
        class="w-full"
        :session-id="sessionId"
        @dirty="dirty = $event"
        @busy="busy = $event"
      />
      <SessionAdd
        v-else
        :key="`general-${sessionId}`"
        :edit-id="sessionId"
        @dirty="dirty = $event"
        @busy="busy = $event"
      />
    </template>
  </div>
</template>
