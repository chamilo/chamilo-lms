<template>
  <section
    v-if="categories.length"
    class="mt-8 w-full"
  >
    <SectionHeader
      :show-student-view-button="false"
      :title="t('Course categories')"
    />

    <div>
      <HomeCourseCategoryTreeNode
        v-for="category in categories"
        :key="category.id"
        :category="category"
        :level="0"
      />
    </div>
  </section>
</template>

<script setup>
import { onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import baseService from "../../services/baseService"
import SectionHeader from "../layout/SectionHeader.vue"
import HomeCourseCategoryTreeNode from "./HomeCourseCategoryTreeNode.vue"

const { t } = useI18n()

const categories = ref([])

onMounted(async () => {
  try {
    const response = await baseService.get("/home-categories-data")
    categories.value = Array.isArray(response.items) ? response.items : []
  } catch (error) {
    console.error(error)
    categories.value = []
  }
})
</script>
