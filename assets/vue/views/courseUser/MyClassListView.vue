<template>
  <section class="space-y-6">
    <SectionHeader :title="t('My classes')">
      <BaseButton
        v-if="canAddClasses"
        :label="t('Add classes')"
        icon="plus"
        :to-url="addClassesUrl"
        type="success"
      />
    </SectionHeader>

    <div
      v-if="loading"
      class="py-6 text-center text-gray-90"
    >
      {{ t("Loading") }}
    </div>

    <div
      v-else-if="classes.length === 0"
      class="py-6 text-center text-gray-90"
    >
      {{ t("No results found") }}
    </div>

    <div
      v-else
      class="space-y-4"
    >
      <article
        v-for="usergroup in classes"
        :key="usergroup.id"
      >
        <SectionHeader
          :show-student-view-button="false"
          :title="usergroup.title"
          size="3"
        >
          <BaseTag
            :label="t(usergroup.groupTypeLabel)"
            :type="usergroup.groupType === SOCIAL_GROUP ? 'success' : 'info'"
          />
        </SectionHeader>
        <p class="whitespace-pre-line text-gray-90">{{ usergroup.description || "-" }}</p>
      </article>
    </div>
  </section>
</template>

<script setup>
import { onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import BaseTag from "../../components/basecomponents/BaseTag.vue"
import courseClassService from "../../services/courseClassService"
import { useNotification } from "../../composables/notification"

const SOCIAL_GROUP = 1

const { t } = useI18n()
const { showErrorNotification } = useNotification()
const route = useRoute()
const classes = ref([])
const loading = ref(false)
const canAddClasses = ref(false)
const addClassesUrl = ref("")

async function loadClasses() {
  loading.value = true

  try {
    const response = await courseClassService.getMyClasses({ id: route.query.id })
    classes.value = response.items || []
    canAddClasses.value = Boolean(response.canAddClasses)
    addClassesUrl.value = response.addClassesUrl || ""
  } catch (error) {
    console.error("[MyClasses] Failed to load classes", error)
    showErrorNotification(error?.response?.data?.detail || error?.message || t("An error occurred"))
  } finally {
    loading.value = false
  }
}

onMounted(loadClasses)
</script>
