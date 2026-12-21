<template>
  <div class="p-6">
    <h1 class="text-2xl font-bold mb-4">{{ t("Completed courses") }}</h1>

    <div
      v-if="loading && certificates.length === 0"
      class="text-gray-90"
    >
      {{ t("Loading") }}...
    </div>

    <div v-else>
      <table class="w-full text-start border-collapse">
        <thead class="bg-gray-20">
          <tr>
            <th class="p-2">{{ t("User") }}</th>
            <th class="p-2">{{ t("Course") }}</th>
            <th class="p-2">{{ t("Session") }}</th>
            <th class="p-2">{{ t("Issued at") }}</th>
            <th class="p-2 text-end">{{ t("Download") }}</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="cert in certificates"
            :key="cert.id"
            class="border-b border-gray-25"
          >
            <td class="p-2">{{ cert.user.name }}</td>
            <td class="p-2">{{ cert.course.title }}</td>
            <td class="p-2">{{ cert.session?.title || "-" }}</td>
            <td class="p-2">{{ cert.issuedAt }}</td>
            <td class="p-2 text-end">
              <BaseAppLink
                v-if="cert.isDownloadAllowed"
                :url="cert.downloadUrl"
                target="_blank"
                rel="noopener"
                class="text-primary hover:underline"
              >
                <i class="mdi mdi-download" />
              </BaseAppLink>
              <span
                v-else
                class="text-gray-50 cursor-not-allowed"
                title="Certificate not accessible."
              >
                <i class="mdi mdi-download" />
              </span>
            </td>
          </tr>
        </tbody>
      </table>

      <div
        v-if="hasMore"
        class="mt-4 text-center"
      >
        <BaseButton
          :disabled="loading"
          :label="t('Load more')"
          icon="arrow-down"
          type="primary"
          @click="loadMore"
        />
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, onMounted } from "vue"
import { useI18n } from "vue-i18n"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import courseService from "../../services/courseService"

const { t } = useI18n()

const certificates = ref([])
const offset = ref(0)
const limit = ref(10)
const hasMore = ref(true)
const loading = ref(false)

async function loadMore() {
  loading.value = true
  const response = await courseService.getCompletedCourses(offset.value, limit.value)
  const items = response?.items || []

  if (items.length > 0) {
    certificates.value.push(...items)
    offset.value += limit.value
    hasMore.value = items.length >= limit.value
  } else {
    hasMore.value = false
  }

  loading.value = false
}

onMounted(() => {
  limit.value = 50
  loadMore().then(() => {
    limit.value = 10
  })
})
</script>
