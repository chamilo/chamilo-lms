<template>
  <div>
    <SectionHeader :title="blog?.title || t('Blogs')" />

    <p
      v-if="blog?.subtitle"
      class="mb-4 text-gray-90"
    >
      {{ blog.subtitle }}
    </p>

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
import { onMounted, watch, ref, computed } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import SectionHeader from "../layout/SectionHeader.vue"
import BaseRouteTabs from "../basecomponents/BaseRouteTabs.vue"
import service from "../../services/blogs"
import { useSecurityStore } from "../../store/securityStore"

const { t } = useI18n()
const route = useRoute()

// Access control (admin/teacher only)
const securityStore = useSecurityStore()
const isAdminOrTeacher = computed(() => securityStore.isAdmin || securityStore.isTeacher)

const tabs = computed(() => {
  const items = [
    { name: "BlogPosts", title: t("Posts") },
    { name: "BlogTasks", title: t("Tasks") },
    { name: "BlogMembers", title: t("Members") },
  ]

  if (isAdminOrTeacher.value) {
    items.push({ name: "BlogsAdmin", title: t("Projects") })
  }

  return items.map(({ name, title }) => ({
    name,
    title,
    to: { name, params: { ...route.params, node: route.params.node ?? "course" }, query: route.query },
  }))
})

const selectedTab = computed(() => {
  const name = "BlogPostDetail" === route.name ? "BlogPosts" : route.name

  return tabs.value.findIndex((tab) => tab.name === name)
})

// Blog meta (title/subtitle)
const blog = ref(null)

async function loadBlogMeta() {
  try {
    const id = Number(route.params.blogId)
    if (!id) {
      blog.value = null
      return
    }
    blog.value = await service.getProject(id)
  } catch (e) {
    console.warn("BlogLayout: failed to fetch blog meta", e)
    blog.value = null
  }
}

onMounted(loadBlogMeta)
watch(() => route.params.blogId, loadBlogMeta)
</script>
