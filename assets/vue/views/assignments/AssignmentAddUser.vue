<template>
  <div>
    <SectionHeader
      :show-student-view-button="false"
      :title="`${t('Assign users')} - ${publicationTitle}`"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
        @click="goBack"
      />
    </SectionHeader>

    <div
      v-if="!loadFailed"
      class="space-y-6"
    >
      <section>
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Users added')"
          size="3"
        />
        <p v-if="isLoadingAdded">{{ t("Loading...") }}</p>
        <ul
          v-else-if="addedUsers.length"
          class="divide-y divide-gray-20"
        >
          <li
            v-for="user in addedUsers"
            :key="user.iid"
            class="flex items-center justify-between gap-4 py-2"
          >
            <span>{{ formatUser(user.user) }}</span>
            <BaseButton
              :label="t('Delete')"
              icon="delete"
              only-icon
              size="small"
              type="danger-text"
              @click="removeUser(user.iid)"
            />
          </li>
        </ul>
        <p v-else>{{ t("No users added yet.") }}</p>
      </section>

      <section>
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Users to add')"
          size="3"
        />
        <BaseInputText
          id="assignment-user-search"
          v-model="search"
          :label="t('Search users by username')"
          name="search"
          @input="debouncedSearch"
        />

        <p v-if="isLoading">{{ t("Loading...") }}</p>
        <template v-else-if="availableUsers.length">
          <ul class="divide-y divide-gray-20">
            <li
              v-for="user in availableUsers"
              :key="user['@id']"
              class="flex items-center justify-between gap-4 py-2"
            >
              <span>{{ formatUser(user.user) }}</span>
              <BaseButton
                :label="t('Add')"
                icon="plus"
                only-icon
                size="small"
                type="success-text"
                @click="addUser(extractIdFromIri(user.user['@id']))"
              />
            </li>
          </ul>

          <div class="mt-4 flex items-center justify-between">
            <BaseButton
              :disabled="currentPage === 1"
              :label="t('Previous')"
              icon="arrow-left"
              type="tertiary-alternative"
              @click="prevPage"
            />
            <span>{{ t("Page") }} {{ currentPage }}</span>
            <BaseButton
              :disabled="!hasNextPage"
              :label="t('Next')"
              icon="arrow-right"
              type="tertiary-alternative"
              @click="nextPage"
            />
          </div>
        </template>
        <p v-else>{{ t("No available users.") }}</p>
      </section>
    </div>
  </div>
</template>
<script setup>
import { ref, onMounted, watch } from "vue"
import assignmentService from "../../services/assignmentService"
import sessionRelCourseRelUserService from "../../services/sessionRelCourseRelUserService"
import courseRelUserService from "../../services/courseRelUserService"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import { useNotification } from "../../composables/notification"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { getCourseContext } from "../../utils/courseContext"
import debounce from "lodash/debounce"

const { t } = useI18n()
const route = useRoute()
const { cid, sid } = getCourseContext()
const notification = useNotification()
const router = useRouter()

const publicationId = parseInt(route.params.id)
const publicationTitle = ref("")
const addedUsers = ref([])
const availableUsers = ref([])
const search = ref("")
const currentPage = ref(1)
const itemsPerPage = 20
const hasNextPage = ref(false)
const isLoading = ref(false)
const isLoadingAdded = ref(false)
const loadFailed = ref(false)

/**
 * Tells the user that the page could not load and hides its content.
 *
 * @param {Error} error
 */
function handleLoadError(error) {
  loadFailed.value = true
  notification.showErrorNotification(error)
}

function extractIdFromIri(iri) {
  return parseInt(iri?.split("/").pop())
}

function formatUser(user) {
  return `${user.fullName} (${user.username})`
}

function prevPage() {
  if (currentPage.value > 1) {
    currentPage.value--
    loadAvailableUsers()
  }
}

function nextPage() {
  currentPage.value++
  loadAvailableUsers()
}

async function loadPublication() {
  try {
    const data = await assignmentService.getPublication(publicationId, { cid, ...(sid && { sid }) })
    publicationTitle.value = data.title
  } catch (e) {
    handleLoadError(e)
  }
}

async function loadAddedUsers() {
  isLoadingAdded.value = true
  try {
    const { items } = await assignmentService.getRelUsers({
      publication: `/api/c_assignments/${publicationId}`,
    })
    addedUsers.value = items
  } catch (e) {
    handleLoadError(e)
  } finally {
    isLoadingAdded.value = false
  }
}

async function loadAvailableUsers() {
  isLoading.value = true
  try {
    const params = {
      status: 5,
      page: currentPage.value,
      itemsPerPage,
      ...(search.value && { search: search.value }),
    }

    if (sid > 0) {
      params.session = sid
      params.course = cid
      const { items, nextPageParams } = await sessionRelCourseRelUserService.findAll(params)
      const currentUserIds = new Set(addedUsers.value.map((u) => u.user["@id"]))

      const userMap = new Map()
      for (const u of items) {
        const id = u.user["@id"]
        if (!currentUserIds.has(id) && !userMap.has(id)) {
          userMap.set(id, { user: u.user })
        }
      }

      availableUsers.value = Array.from(userMap.values())
      hasNextPage.value = !!nextPageParams
    } else if (cid > 0) {
      params.course = cid
      const { items, nextPageParams } = await courseRelUserService.findAll(params)
      const currentUserIds = new Set(addedUsers.value.map((u) => u.user["@id"]))

      const userMap = new Map()
      for (const u of items) {
        const id = u.user["@id"]
        if (!currentUserIds.has(id) && !userMap.has(id)) {
          userMap.set(id, u)
        }
      }

      availableUsers.value = Array.from(userMap.values())
      hasNextPage.value = !!nextPageParams
    } else {
      availableUsers.value = []
      hasNextPage.value = false
    }
  } catch (e) {
    handleLoadError(e)
  } finally {
    isLoading.value = false
  }
}

const debouncedSearch = debounce(() => {
  currentPage.value = 1
  loadAvailableUsers()
}, 500)

async function addUser(userId) {
  try {
    await assignmentService.addRelUser({
      publication: `/api/c_assignments/${publicationId}`,
      user: `/api/users/${userId}`,
    })
    notification.showSuccessNotification(t("User added"))
    await loadAddedUsers()
    await loadAvailableUsers()
  } catch (e) {
    notification.showErrorNotification(t("Error adding user"))
  }
}

async function removeUser(relId) {
  try {
    await assignmentService.removeRelUser(relId)
    notification.showSuccessNotification(t("User removed"))
    await loadAddedUsers()
    await loadAvailableUsers()
  } catch (e) {
    notification.showErrorNotification(t("Error removing user"))
  }
}

function goBack() {
  router.push({
    name: "AssignmentDetail",
    params: { id: publicationId },
    query: route.query,
  })
}

onMounted(() => {
  loadPublication()
  loadAddedUsers()
  loadAvailableUsers()
})
</script>
