<template>
  <SectionHeader
    :show-student-view-button="false"
    :title="event?.title ?? t('Event')"
  >
    <BaseButton
      :label="t('Back')"
      :route="listRoute"
      icon="back"
      only-icon
      type="tertiary-alternative-text"
    />
    <BaseButton
      v-if="canDelete"
      :label="t('Delete')"
      icon="delete"
      only-icon
      type="danger-text"
      @click="confirmDelete"
    />
  </SectionHeader>

  <Loading :visible="isLoading" />
</template>

<script setup>
import { computed, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import Loading from "../../components/Loading.vue"
import { useNotification } from "../../composables/notification"
import { useConfirmation } from "../../composables/useConfirmation"
import calendarEventService from "../../services/ccalendarevent"
import { useSecurityStore } from "../../store/securityStore"
import { getResourceIri } from "../../utils/resourceIri"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { showErrorNotification, showSuccessNotification } = useNotification()
const { requireConfirmation } = useConfirmation()
const securityStore = useSecurityStore()

const event = ref(null)
const isLoading = ref(true)

const listRoute = computed(() => {
  const query = { ...route.query }
  delete query.id

  return { name: "CCalendarEventList", query }
})

// The API checks the same rule.
const canDelete = computed(
  () =>
    null !== event.value &&
    (securityStore.isAdmin || event.value.resourceNode?.creator?.["@id"] === securityStore.user?.["@id"]),
)

/**
 * Asks for confirmation, deletes the event and goes back to the agenda.
 */
function confirmDelete() {
  requireConfirmation({
    message: t("Are you sure you want to delete {0}?", [event.value.title]),
    accept: async () => {
      try {
        await calendarEventService.deleteEvent(event.value["@id"])
        showSuccessNotification(t("Deleted"))
        await router.push(listRoute.value)
      } catch (error) {
        showErrorNotification(error)
      }
    },
  })
}

onMounted(async () => {
  const iri = getResourceIri(route.query.id, "c_calendar_events")

  if (!iri) {
    await router.replace(listRoute.value)

    return
  }

  try {
    event.value = await calendarEventService.findEvent(iri)
  } catch (error) {
    showErrorNotification(error)
  } finally {
    isLoading.value = false
  }
})
</script>
