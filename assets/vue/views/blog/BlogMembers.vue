<template>
  <div>
    <SectionHeader
      :show-student-view-button="false"
      :title="t('Members')"
      size="3"
    >
      <BaseButton
        :label="t('Add')"
        icon="user-add"
        type="success"
        @click="openPicker"
      />
    </SectionHeader>

    <BaseInputText
      id="m-q"
      v-model="q"
      :label="t('Search for members...')"
      name="member_search"
    />

    <Skeleton
      v-if="loadingMembers"
      height="3rem"
    />

    <p
      v-else-if="!filteredMembers.length"
      class="py-4 text-center text-gray-90"
    >
      {{ t("No members found.") }}
    </p>

    <ul
      v-else
      class="divide-y divide-gray-25"
    >
      <li
        v-for="m in filteredMembers"
        :key="m.relId"
        class="flex items-center justify-between py-3"
      >
        <div class="flex items-center gap-3">
          <BaseUserAvatar
            :alt="m.name"
            :image-url="m.avatar || ''"
          />
          <div class="text-body-2">
            <div class="font-semibold">{{ m.name }}</div>
            <div class="text-caption text-gray-90">{{ m.role }}</div>
          </div>
        </div>

        <BaseButton
          :disabled="removing === m.relId"
          :label="t('Remove')"
          icon="user-delete"
          only-icon
          size="small"
          type="danger-text"
          @click="removeMember(m)"
        />
      </li>
    </ul>

    <BaseDialog
      v-model:is-visible="showPicker"
      :close-label="t('Close')"
      :style="{ width: '42rem' }"
      :title="t('Add members')"
      header-icon="user-add"
    >
      <BaseInputText
        id="pool-q"
        v-model="poolQ"
        :help-text="`${t('Total')}: ${filteredPool.length}`"
        :label="t('Search for users in course/session...')"
        name="pool_search"
      />

      <Skeleton
        v-if="loadingPool"
        height="3rem"
      />
      <p
        v-else-if="!filteredPool.length"
        class="py-4 text-center text-gray-90"
      >
        {{ t("No users available.") }}
      </p>
      <ul
        v-else
        class="max-h-[360px] divide-y divide-gray-25 overflow-auto"
      >
        <li
          v-for="u in filteredPool"
          :key="u.id"
          class="flex items-center justify-between py-3 pe-2"
        >
          <div class="flex items-center gap-3">
            <BaseUserAvatar
              :alt="u.name"
              :image-url="u.avatar || ''"
            />
            <div class="text-body-2">
              <div class="font-semibold">{{ u.name }}</div>
              <div class="text-caption text-gray-90">{{ u.meta }}</div>
            </div>
          </div>

          <BaseButton
            :disabled="addingUserId === u.id"
            :label="t('Add')"
            icon="plus"
            size="small"
            type="success"
            @click="addUser(u)"
          />
        </li>
      </ul>
    </BaseDialog>
  </div>
</template>

<script setup>
/**
 * Blog members manager:
 * - Lists current blog members (from c_blog_rel_user)
 * - Lets you add users enrolled in the course or session
 * - Simple modal "picker" with search
 */
import Skeleton from "primevue/skeleton"
import { computed, onMounted, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseDialog from "../../components/basecomponents/BaseDialog.vue"
import BaseUserAvatar from "../../components/basecomponents/BaseUserAvatar.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import service from "../../services/blogs"

const { t } = useI18n()
const route = useRoute()
const blogId = Number(route.params.blogId)

const loadingMembers = ref(true)
const members = ref([])          // { relId, userId, name, avatar, role }
const removing = ref(null)

const showPicker = ref(false)
const loadingPool = ref(false)
const pool = ref([])             // [{ id, name, avatar, meta }]
const addingUserId = ref(null)

const q = ref("")      // search in current members
const poolQ = ref("")  // search in pool

const filteredMembers = computed(() => {
  const v = q.value.trim().toLowerCase()
  if (!v) return members.value
  return members.value.filter(m => m.name.toLowerCase().includes(v))
})

const filteredPool = computed(() => {
  const v = poolQ.value.trim().toLowerCase()
  if (!v) return pool.value
  return pool.value.filter(u => u.name.toLowerCase().includes(v))
})

async function loadMembers() {
  loadingMembers.value = true
  try {
    members.value = await service.listBlogMembers(blogId)
  } finally {
    loadingMembers.value = false
  }
}

async function openPicker() {
  showPicker.value = true
  await loadPool()
}

watch(showPicker, (visible) => {
  if (!visible) {
    pool.value = []
    poolQ.value = ""
  }
})

async function loadPool() {
  loadingPool.value = true
  try {
    // Load all course/session users and subtract the ones already in the blog
    const [allUsers, current] = await Promise.all([
      service.listCourseOrSessionUsers(),
      service.listBlogMembers(blogId),
    ])
    const currentIds = new Set(current.map(m => m.userId))
    pool.value = allUsers.filter(u => !currentIds.has(u.id))
  } finally {
    loadingPool.value = false
  }
}

async function addUser(u) {
  addingUserId.value = u.id
  try {
    await service.addBlogMember(blogId, u.id)
    await loadMembers()
    pool.value = pool.value.filter(x => x.id !== u.id)
  } finally {
    addingUserId.value = null
  }
}

async function removeMember(m) {
  removing.value = m.relId
  try {
    await service.removeBlogMember(m.relId)
    await loadMembers()
  } finally {
    removing.value = null
  }
}

onMounted(loadMembers)
</script>
