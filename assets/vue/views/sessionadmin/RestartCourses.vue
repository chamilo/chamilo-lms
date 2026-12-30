<template>
  <div class="space-y-4">
    <h1 class="text-2xl font-bold text-gray-90">
      {{ t("Restartable courses") }}
    </h1>

    <div
      v-for="item in list"
      :key="`${item.user.id}-${item.session.id}-${item.course.id}`"
      class="p-4 bg-white rounded-xl shadow border border-gray-25 flex justify-between items-center"
    >
      <div>
        <p class="text-base font-medium">
          <span class="font-semibold">{{ item.user.name }}</span>
          &mdash; <span class="text-gray-90">{{ item.course.title }}</span> &mdash;
          <span class="text-gray-90">{{ item.session.title }}</span>
        </p>
        <p class="text-sm text-gray-90">{{ t("Ended") }}: {{ formatDate(item.session.endDate) }}</p>
      </div>

      <BaseButton
        :disabled="actionLoading"
        :label="t('Extend one week')"
        icon="clock"
        size="small"
        type="secondary"
        @click="extend(item)"
      />
    </div>

    <div class="flex justify-center mt-4">
      <BaseButton
        v-if="!loading && hasMore"
        :label="t('Load more')"
        icon="arrow-down"
        type="primary-text"
        @click="loadMore"
      />
    </div>
  </div>
</template>

<script setup>
import { ref, onMounted } from "vue"
import { useI18n } from "vue-i18n"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import courseService from "../../services/courseService"
import { useNotification } from "../../composables/notification"

const { t } = useI18n()
const { showSuccessNotification, showErrorNotification } = useNotification()
const list = ref([])
const offset = ref(0)
const limit = 10
const loading = ref(false)
const actionLoading = ref(false)
const hasMore = ref(true)

const formatDate = (d) => new Date(d).toLocaleDateString()

async function loadMore() {
  if (loading.value) return
  loading.value = true
  try {
    const res = await courseService.getRestartableCourses(offset.value, limit)
    list.value.push(...res.items)
    offset.value += limit
    hasMore.value = res.count === limit
  } catch {
    showErrorNotification(t("Could not load data"))
  } finally {
    loading.value = false
  }
}

async function extend(item) {
  if (actionLoading.value) return
  actionLoading.value = true
  try {
    const { newEndDate } = await courseService.extendSessionByWeek(
      item.session.id,
      item.user.id,
      item.course.id
    )

    item.session = { ...item.session, endDate: newEndDate }
    showSuccessNotification(t("Session extended"))
  } catch {
    showErrorNotification(t("Action failed"))
  } finally {
    actionLoading.value = false
  }
}

onMounted(loadMore)
</script>
