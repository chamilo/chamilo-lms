<template>
  <div class="grid gap-4 md:grid-cols-[280px,1fr]">
    <!-- LEFT SIDEBAR -->
    <aside class="space-y-4">
      <BaseCalendar
        id="cal-test"
        v-model="dateFilter"
        :label="t('Calendar')"
        show-inline
      />

      <div>
        <BaseInputText
          id="blog-q"
          v-model="q"
          :label="t('Search')"
          name="search"
        />
        <BaseButton
          :label="t('Search')"
          class="w-full"
          icon="search"
          type="primary"
          @click="reload()"
        />
      </div>

      <div>
        <SectionHeader
          :show-student-view-button="false"
          :title="t('My tasks')"
          size="4"
        />
        <MyTasksPanel
          :assignments="assignments"
          :tasks="tasks"
        />
      </div>
    </aside>

    <!-- MAIN PANEL -->
    <section>
      <SectionHeader
        :show-student-view-button="false"
        :title="t(viewMode === 'posts' ? 'Posts' : 'Tasks')"
        size="3"
      >
        <BaseButton
          :label="t('Posts')"
          :type="viewMode === 'posts' ? 'primary' : 'tertiary-alternative'"
          icon="comment"
          @click="setMode('posts')"
        />
        <BaseButton
          :label="t('Tasks')"
          :type="viewMode === 'tasks' ? 'primary' : 'tertiary-alternative'"
          icon="clipboard-check"
          @click="setMode('tasks')"
        />
        <BaseButton
          v-if="viewMode === 'posts'"
          :label="t('New post')"
          icon="plus"
          type="success"
          @click="openCreate"
        />
        <BaseButton
          v-else
          :label="t('New task')"
          icon="plus"
          type="success"
          @click="showCreateTask = true"
        />
      </SectionHeader>

      <div class="grid gap-x-4 md:grid-cols-2">
        <BaseSelect
          v-if="viewMode === 'posts'"
          id="blog-post-sort"
          v-model="sort"
          :label="t('Sort by')"
          :options="sortOptions"
          name="sort"
        />
        <BaseSelect
          v-else
          id="blog-task-sort"
          v-model="taskSort"
          :label="t('Sort by')"
          :options="taskSortOptions"
          name="task_sort"
        />
        <BaseSelect
          v-if="viewMode === 'posts'"
          id="blog-page-size"
          v-model="pageSize"
          :label="t('Results per page')"
          :options="pageSizeOptions"
          name="page_size"
        />
      </div>

      <div>
        <div
          class="mb-2 text-caption text-gray-90"
          aria-live="polite"
        >
          <template v-if="loading">{{ t("Loading...") }}</template>
          <template v-else-if="viewMode === 'posts'">
            {{ t("Showing {0} posts", [total]) }}
            <template v-if="dateFilter">— {{ t("Filtered by {0}", [abbreviatedDate(dateFilter)]) }}</template>
          </template>
          <template v-else>{{ t("Showing {0} tasks", [tasksFiltered.length]) }}</template>
        </div>

        <!-- POSTS MODE -->
        <template v-if="viewMode === 'posts'">
          <div
            v-if="loading"
            class="space-y-3"
          >
            <Skeleton
              v-for="i in 3"
              :key="i"
              height="3rem"
            />
          </div>

          <div
            v-else-if="!rows.length"
            class="py-6 text-center text-gray-90"
          >
            {{ t("No posts") }}
          </div>

          <ul
            v-else
            class="divide-y divide-gray-25"
          >
            <li
              v-for="row in rows"
              :key="row.id"
              class="cursor-pointer p-4 hover:bg-gray-10"
              @click="go(row)"
            >
              <div class="flex items-start justify-between">
                <div>
                  <BaseAppLink
                    :to="{
                      name: 'BlogPostDetail',
                      params: { ...route.params, postId: row.id },
                      query: route.query,
                    }"
                    class="font-semibold"
                    @click.stop
                  >
                    {{ row.title }}
                  </BaseAppLink>
                  <div class="mt-1 flex items-center gap-3 text-caption text-gray-90">
                    <span v-if="row.tags?.length"> — {{ row.tags.join(", ") }} </span>
                    <span>{{ t("By") }} {{ row.author }} · {{ abbreviatedDatetime(row.date) }}</span>

                    <!-- Attachments indicator -->
                    <span
                      v-if="(attachCount[row.id] ?? row.attachmentsCount ?? 0) > 0"
                      class="flex items-center gap-1"
                    >
                      <BaseIcon
                        icon="attachment"
                        size="small"
                      />
                      {{ attachCount[row.id] ?? row.attachmentsCount }}
                    </span>
                  </div>
                  <div class="mt-2 text-body-2 text-gray-90">{{ row.excerpt }}</div>
                </div>
                <div class="shrink-0 text-end text-caption text-gray-90">
                  <div>{{ t("{0} comment(s)", [row.comments]) }}</div>
                  <div class="mt-1 flex items-center gap-1 justify-end">
                    <BaseIcon
                      class="text-warning"
                      icon="star"
                      size="small"
                    />
                    <span>{{ (ratings[row.id]?.average ?? 0).toFixed(1) }}</span>
                  </div>
                </div>
              </div>
            </li>
          </ul>

          <div class="mt-4 flex items-center justify-between">
            <div class="text-caption text-gray-90">
              {{ t("Page {0} of {1}", [page, pages]) }}
            </div>
            <div class="flex gap-2">
              <BaseButton
                :disabled="page <= 1"
                :label="t('Prev')"
                icon="arrow-left"
                type="tertiary-alternative"
                @click="page--"
              />
              <BaseButton
                :disabled="page >= pages"
                :label="t('Next')"
                icon="arrow-right"
                type="tertiary-alternative"
                @click="page++"
              />
            </div>
          </div>
        </template>

        <!-- TASKS MODE -->
        <template v-else>
          <div
            v-if="!tasksFiltered.length"
            class="py-6 text-center text-gray-90"
          >
            {{ t("No tasks") }}
          </div>
          <div
            v-else
            class="divide-y divide-gray-25"
          >
            <div
              v-for="task in tasksFiltered"
              :key="task.id"
              class="flex items-start justify-between gap-4 py-3"
            >
              <div>
                <div class="font-semibold">{{ task.title }}</div>
                <div class="text-body-2 text-gray-90">{{ task.description }}</div>
              </div>
              <span
                :style="{ background: task.color }"
                class="rounded px-2 py-1 text-caption text-white"
              >
                {{ task.system ? t("System") : t("Task") }}
              </span>
            </div>
          </div>
        </template>
      </div>
    </section>

    <!-- DIALOGS -->
    <PostCreateDialog
      v-if="showCreate"
      @close="showCreate = false"
      @created="onCreated"
    />
    <TaskCreateDialog
      v-if="showCreateTask"
      @close="showCreateTask = false"
      @created="reloadTasks"
    />
  </div>
</template>

<script setup>
import Skeleton from "primevue/skeleton"
import { computed, onMounted, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import { storeToRefs } from "pinia"
import { DateTime } from "luxon"

import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import MyTasksPanel from "../../components/blog/MyTasksPanel.vue"
import PostCreateDialog from "../../components/blog/PostCreateDialog.vue"
import BaseCalendar from "../../components/basecomponents/BaseCalendar.vue"
import TaskCreateDialog from "../../components/blog/TaskCreateDialog.vue"
import BaseIcon from "../../components/basecomponents/BaseIcon.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"

import service from "../../services/blogs"
import { useSecurityStore } from "../../store/securityStore"
import { useCidReqStore } from "../../store/cidReq"
import { useFormatDate } from "../../composables/formatDate"

const { t } = useI18n()
const router = useRouter()
const route = useRoute()

// Course/session context + current user
const cidReqStore = useCidReqStore()
const { session } = storeToRefs(cidReqStore)

const securityStore = useSecurityStore()
const currentUser = computed(() => securityStore.user)

const { abbreviatedDatetime, abbreviatedDate } = useFormatDate()

// Blog metadata
const blogTitle = ref("")
const blogSubtitle = ref("")

async function loadBlogMeta() {
  const blogId = Number(route.params.blogId)
  try {
    if (typeof service.getProject === "function") {
      const meta = await service.getProject(blogId)
      blogTitle.value = meta?.title || ""
      blogSubtitle.value = meta?.subtitle || ""
      return
    }
  } catch (e) {
    console.warn("getProject() failed, falling back to getBlog()", e)
  }

  try {
    const meta = await service.getBlog(blogId)
    blogTitle.value = meta?.title || ""
    blogSubtitle.value = meta?.subtitle || ""
  } catch (e) {
    console.warn("loadBlogMeta() failed", e)
    blogTitle.value = ""
    blogSubtitle.value = ""
  }
}

// Sidebar state
const dateFilter = ref(new Date())

watch(dateFilter, () => {
  page.value = 1
  reload()
})

// Top filters
const viewMode = ref("posts") // 'posts' | 'tasks'
function setMode(m) {
  viewMode.value = m
}
const q = ref("")
const sort = ref("dateCreation:desc") // API field is dateCreation
const taskSort = ref("title:asc")

// Pagination
const page = ref(1)
const pageSize = ref(10)
const total = ref(0)
const pages = computed(() => Math.max(1, Math.ceil(total.value / pageSize.value)))

// Posts data
const rows = ref([])
const loading = ref(false)
const ratings = ref({}) // { [postId]: { average, count } }
const attachCount = ref({}) // { [postId]: number }

const sortOptions = computed(() => [
  { label: t("Newest first"), value: "dateCreation:desc" },
  { label: t("Oldest first"), value: "dateCreation:asc" },
  { label: t("Title A–Z"), value: "title:asc" },
  { label: t("Title Z–A"), value: "title:desc" },
])
const taskSortOptions = computed(() => [
  { label: t("Title A–Z"), value: "title:asc" },
  { label: t("Title Z–A"), value: "title:desc" },
])
const pageSizeOptions = [
  { label: "10", value: 10 },
  { label: "20", value: 20 },
  { label: "50", value: 50 },
]

// Load posts from API
async function loadPosts() {
  loading.value = true
  const blogId = Number(route.params.blogId)
  try {
    const { rows: data, total: tot } = await service.listPostsApi({
      blogId,
      page: page.value,
      pageSize: pageSize.value,
      q: q.value,
      order: sort.value,
    })

    // Optional date filter (client-side)
    const filtered = dateFilter.value
      ? data.filter((p) => {
          const d = DateTime.fromISO(p.date)

          return d.hasSame(dateFilter.value, "day")
        })
      : data

    rows.value = filtered
    total.value = dateFilter.value ? filtered.length : tot

    // Ratings prefetch
    const ids = filtered.map((p) => p.id)
    ratings.value = await service.getManyPostRatingsApi(blogId, ids)

    // Attachments count (use provided count if present, otherwise fetch)
    attachCount.value = {}
    await Promise.all(
      filtered.map(async (p) => {
        if (typeof p.attachmentsCount === "number") {
          attachCount.value[p.id] = p.attachmentsCount
          return
        }
        const list = await service.listPostAttachmentsApi(p.id)
        attachCount.value[p.id] = Array.isArray(list) ? list.length : 0
      }),
    )
  } catch (e) {
    // Keep UI clean when API fails: no mock data.

    console.warn("loadPosts() error", e)
    rows.value = []
    total.value = 0
    ratings.value = {}
    attachCount.value = {}
  } finally {
    loading.value = false
  }
}

async function reload() {
  if (viewMode.value === "posts") await loadPosts()
}

watch([q, sort, page, pageSize], () => {
  if (viewMode.value === "posts") loadPosts()
})
watch(viewMode, () => {
  if (viewMode.value === "posts") {
    loadPosts()
  } else {
    reloadTasks()
  }
})

function go(row) {
  router.push({
    name: "BlogPostDetail",
    params: { blogId: route.params.blogId, postId: row.id },
    query: route.query,
  })
}

// Create post dialog
const showCreate = ref(false)
function openCreate() {
  showCreate.value = true
}
async function onCreated() {
  showCreate.value = false
  page.value = 1
  await loadPosts()
}

// Tasks (only for current user and current session)
const tasks = ref([])
const assignments = ref([])

async function reloadTasks() {
  const blogId = Number(route.params.blogId)
  try {
    tasks.value = await service.listTasks(blogId)
  } catch (e) {
    console.warn("reloadTasks() error", e)
    tasks.value = []
  }
}

const tasksFiltered = computed(() => {
  let out = [...tasks.value]
  const [f, d] = (taskSort.value || "title:asc").split(":")
  out.sort((a, b) => (a[f] > b[f] ? 1 : -1) * (d === "desc" ? -1 : 1))
  return out
})

async function reloadAssignments() {
  const blogId = Number(route.params.blogId)
  const sid = session.value?.id || 0
  try {
    // If the endpoint supports filtering by user, pass it too
    if (typeof service.listMyAssignments === "function" && currentUser.value?.id) {
      assignments.value = await service.listMyAssignments({
        blogId,
        sessionId: sid,
        userId: currentUser.value.id,
      })
    } else {
      assignments.value = await service.listAssignments({ blogId, sessionId: sid })
    }
  } catch (e) {
    console.warn("reloadAssignments() error", e)
    assignments.value = []
  }
}

onMounted(async () => {
  await loadBlogMeta()
  await reloadTasks()
  await reloadAssignments()
  await loadPosts()
})
</script>
