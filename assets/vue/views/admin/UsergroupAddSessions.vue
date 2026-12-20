<script setup>
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import { ref, computed, onMounted } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import usergroupAdminService from "../../services/usergroupAdminService"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()

const groupId = computed(() => Number(route.params.id))

const groupTitle = ref("")
const allSessions = ref([])
const selectedIds = ref(new Set())
const keyword = ref("")
const isLoading = ref(false)
const isSaving = ref(false)
const errorMessage = ref("")

const sessionsInGroup = computed(() => allSessions.value.filter((s) => selectedIds.value.has(s.id)))

const sessionsNotInGroup = computed(() => {
  const kw = keyword.value.trim().toLowerCase()
  return allSessions.value.filter((s) => {
    if (selectedIds.value.has(s.id)) return false
    if (kw && !s.label.toLowerCase().includes(kw)) return false
    return true
  })
})

async function loadData() {
  isLoading.value = true
  errorMessage.value = ""
  try {
    const data = await usergroupAdminService.getSessionsData(groupId.value)
    groupTitle.value = data.groupTitle
    const merged = [...data.sessionsInGroup, ...data.sessionsNotInGroup].sort((a, b) => a.label.localeCompare(b.label))
    allSessions.value = merged
    selectedIds.value = new Set(data.sessionsInGroup.map((s) => s.id))
  } catch {
    errorMessage.value = t("An error occurred. Please try again.")
  } finally {
    isLoading.value = false
  }
}

function moveToGroup(session) {
  selectedIds.value = new Set([...selectedIds.value, session.id])
}

function moveFromGroup(session) {
  const next = new Set(selectedIds.value)
  next.delete(session.id)
  selectedIds.value = next
}

function moveAllToGroup() {
  selectedIds.value = new Set([...selectedIds.value, ...sessionsNotInGroup.value.map((s) => s.id)])
}

function moveAllFromGroup() {
  selectedIds.value = new Set()
}

async function save() {
  isSaving.value = true
  errorMessage.value = ""
  try {
    const formData = new FormData()
    selectedIds.value.forEach((id) => formData.append("sessionIds[]", String(id)))
    await usergroupAdminService.saveSessions(groupId.value, formData)
    await router.push({ name: "AdminUsergroupList" })
  } catch {
    errorMessage.value = t("An error occurred. Please try again.")
    isSaving.value = false
  }
}

onMounted(() => {
  loadData()
})
</script>

<template>
  <div class="flex flex-col gap-8">
    <SectionHeader :title="t('Subscribe class to sessions')">
      <BaseButton
        :label="t('Back')"
        icon="back"
        type="tertiary-alternative"
        :route="{ name: 'AdminUsergroupList' }"
      />
    </SectionHeader>

    <div
      v-if="groupTitle"
      class="text-xl font-semibold text-gray-90"
    >
      {{ t("Subscribe class to sessions") }}: {{ groupTitle }}
    </div>

    <BaseMessage
      v-if="errorMessage"
      type="danger"
      variant="light"
    >
      {{ errorMessage }}
    </BaseMessage>

    <div class="max-w-md">
      <BaseInputText
        id="usergroup-session-keyword"
        v-model="keyword"
        :help-text="t('Search by title')"
        :label="t('Search')"
        name="keyword"
      />
    </div>

    <div
      v-if="isLoading"
      class="text-gray-90 text-sm"
    >
      {{ t("Loading") }}...
    </div>
    <div
      v-else
      class="flex flex-col md:flex-row gap-6 items-start"
    >
      <div class="flex-1 flex flex-col gap-2">
        <div class="font-medium text-gray-90">{{ t("Sessions not subscribed") }}</div>
        <div class="border border-gray-25 rounded overflow-y-auto h-80 bg-white">
          <ul class="divide-y divide-gray-20">
            <li
              v-for="session in sessionsNotInGroup"
              :key="session.id"
              class="flex items-center justify-between px-3 py-1.5 text-sm hover:bg-gray-10 cursor-pointer"
              @dblclick="moveToGroup(session)"
            >
              <span>{{ session.label }}</span>
              <BaseButton
                :label="t('Add')"
                icon="chevron-right"
                only-icon
                size="small"
                type="success-text"
                @click="moveToGroup(session)"
              />
            </li>
          </ul>
        </div>
        <div class="text-xs text-gray-90">
          {{ t("{0} sessions", [sessionsNotInGroup.length]) }}
        </div>
      </div>

      <div class="flex flex-col items-center justify-center gap-4 mt-8">
        <BaseButton
          :label="t('Add all')"
          icon="chevron-double-right"
          only-icon
          type="success"
          @click="moveAllToGroup"
        />
        <BaseButton
          :label="t('Remove all')"
          icon="chevron-double-left"
          only-icon
          type="danger"
          @click="moveAllFromGroup"
        />
      </div>

      <div class="flex-1 flex flex-col gap-2">
        <div class="font-medium text-gray-90">{{ t("Sessions in group") }}</div>
        <div class="border border-gray-25 rounded overflow-y-auto h-80 bg-white">
          <ul class="divide-y divide-gray-20">
            <li
              v-for="session in sessionsInGroup"
              :key="session.id"
              class="flex items-center justify-between px-3 py-1.5 text-sm hover:bg-gray-10 cursor-pointer"
              @dblclick="moveFromGroup(session)"
            >
              <BaseButton
                :label="t('Remove')"
                icon="chevron-left"
                only-icon
                size="small"
                type="danger-text"
                @click="moveFromGroup(session)"
              />
              <span>{{ session.label }}</span>
            </li>
          </ul>
        </div>
        <div class="text-xs text-gray-90">
          {{ t("{0} sessions", [sessionsInGroup.length]) }}
        </div>
      </div>
    </div>

    <div class="flex gap-4 mt-4">
      <BaseButton
        :label="t('Subscribe class to sessions')"
        icon="sessions"
        type="success"
        :disabled="isSaving"
        @click="save"
      />
      <BaseButton
        :label="t('Cancel')"
        icon="back"
        type="tertiary-alternative"
        :route="{ name: 'AdminUsergroupList' }"
      />
    </div>
  </div>
</template>
