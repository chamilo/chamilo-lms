<template>
  <div class="flex flex-col gap-8">
    <SectionHeader
      :title="t('Issued badge information')"
      :show-student-view-button="false"
    >
      <BaseButton
        v-if="origin"
        :label="t('Back')"
        :to-url="origin"
        icon="back"
        only-icon
        type="primary-text"
      />
      <BaseButton
        v-if="data?.canManage"
        :label="t('Assign skill')"
        :route="{ name: 'SkillAssign', params: { userId: data.user.id } }"
        icon="shield-star"
        type="success"
      />
    </SectionHeader>

    <BaseMessage
      v-if="hasError"
      type="danger"
    >
      {{ t("Skill not found") }}
    </BaseMessage>

    <p
      v-else-if="data && !data.badges.length"
      class="text-body-2 text-gray-90"
    >
      {{ t("No results found") }}
    </p>

    <section
      v-for="badge in data?.badges || []"
      :key="badge.id"
      class="flex flex-col gap-8 md:flex-row"
    >
      <aside class="flex w-full shrink-0 flex-col items-center gap-4 rounded-lg border border-gray-25 p-4 md:w-64">
        <img
          :src="data.skill.image"
          :alt="data.skill.title"
          class="h-32 w-32 object-contain"
        />
        <div class="text-center">
          <p class="text-body-1 font-semibold">{{ data.skill.title }}</p>
          <p v-if="data.skill.shortCode">{{ data.skill.shortCode }}</p>
        </div>
        <p
          v-if="data.skill.description"
          class="whitespace-pre-line text-center text-body-2"
        >
          {{ data.skill.description }}
        </p>
        <div
          v-if="data.skill.criteria"
          class="text-center text-body-2"
        >
          <h3 class="text-body-2 font-semibold">{{ t("Criteria to earn the badge") }}</h3>
          <p class="whitespace-pre-line">{{ data.skill.criteria }}</p>
        </div>

        <BadgeExportVersions
          v-if="Object.keys(badge.exportLinks).length"
          :links="badge.exportLinks"
          class="justify-center"
        />
        <a
          v-if="badge.assertionUrl"
          :href="badge.assertionUrl"
          class="text-caption underline"
          rel="noopener noreferrer"
          target="_blank"
        >
          {{ t("Export badge") }} · v2
        </a>
        <div
          v-if="data.canShare"
          class="flex flex-col items-center gap-2"
        >
          <h3 class="text-body-2 font-semibold">{{ t("Share with your friends") }}</h3>
          <div class="flex gap-4">
            <a
              v-for="network in shareLinks(badge)"
              :key="network.name"
              :aria-label="network.name"
              :href="network.url"
              rel="noopener noreferrer"
              target="_blank"
            >
              <span
                :class="network.icon"
                aria-hidden="true"
                class="mdi text-2xl"
              />
            </a>
          </div>
        </div>
      </aside>

      <div class="flex min-w-0 grow flex-col gap-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
          <div>
            <h3 class="text-body-1 font-semibold">{{ t("Recipient details") }}</h3>
            <p>{{ data.user.fullName }}</p>
          </div>
          <BaseButton
            v-if="badge.canRemove"
            :disabled="isSaving"
            :label="t('Remove')"
            icon="delete"
            type="danger"
            @click="confirmRemoval"
          />
        </div>

        <div>
          <h3 class="text-body-1 font-semibold">{{ t("Skill acquired at") }}</h3>
          <p>
            {{ abbreviatedDatetime(badge.acquiredAt) }}<template v-if="badge.source"> · {{ badge.source }}</template>
          </p>
        </div>

        <div v-if="badge.argumentation">
          <h3 class="text-body-1 font-semibold">{{ t("Argumentation") }}</h3>
          <p
            v-if="badge.argumentationAuthor"
            class="text-body-2 text-gray-90"
          >
            {{ badge.argumentationAuthor }}
          </p>
          <p class="whitespace-pre-line">{{ badge.argumentation }}</p>
        </div>

        <div v-if="data.showLevels">
          <h3 class="text-body-1 font-semibold">{{ t("Level acquired") }}</h3>
          <p>{{ badge.level || t("No level acquired yet") }}</p>
          <form
            v-if="data.levels.length"
            class="mt-4 flex flex-wrap items-start gap-4"
            @submit.prevent="saveLevel(badge)"
          >
            <BaseSelect
              :id="`badge-level-${badge.id}`"
              v-model="forms[badge.id].level"
              :label="t('Change acquired level')"
              :options="data.levels"
              class="w-64"
            />
            <BaseButton
              :disabled="isSaving || !forms[badge.id].level"
              :label="t('Save')"
              icon="save"
              is-submit
              type="success"
            />
          </form>
        </div>

        <div class="flex flex-col gap-4">
          <h3 class="text-body-1 font-semibold">
            {{ t("Comments") }}: {{ badge.commentsCount }} · {{ t("Average rating") }}: {{ badge.average }}
          </h3>
          <form
            v-if="data.canManage"
            class="flex flex-col gap-4 rounded-lg border border-gray-25 p-4"
            @submit.prevent="saveComment(badge)"
          >
            <BaseTextArea
              :id="`badge-comment-${badge.id}`"
              v-model="forms[badge.id].text"
              :label="t('New comment')"
            />
            <p class="text-body-2">
              {{
                t("On a grade of 1 to 10, how well did you observe that this person could put this skill in practice?")
              }}
            </p>
            <div class="flex flex-wrap items-start gap-4">
              <BaseSelect
                :id="`badge-value-${badge.id}`"
                v-model="forms[badge.id].value"
                :label="t('Value')"
                :options="VALUES"
                allow-clear
                class="w-32"
              />
              <BaseButton
                :disabled="isSaving || !forms[badge.id].text.trim()"
                :label="t('Add comment')"
                icon="comment"
                is-submit
                type="success"
              />
            </div>
          </form>
          <article
            v-for="comment in badge.comments"
            :key="comment.id"
            class="flex items-start justify-between gap-4 rounded-lg border border-gray-25 p-4"
          >
            <div class="min-w-0">
              <h4 class="text-body-1 font-semibold">{{ comment.author }}</h4>
              <p class="text-caption text-gray-90">{{ abbreviatedDatetime(comment.date) }}</p>
              <p class="mt-2 whitespace-pre-line">{{ comment.text }}</p>
            </div>
            <span
              v-if="comment.value"
              class="shrink-0 font-semibold"
              >{{ comment.value }}/10</span
            >
          </article>
        </div>
      </div>
    </section>
  </div>
</template>

<script setup>
import { computed, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTextArea from "../../components/basecomponents/BaseTextArea.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import BadgeExportVersions from "../../components/skill/BadgeExportVersions.vue"
import { useFormatDate } from "../../composables/formatDate"
import { useNotification } from "../../composables/notification"
import { useConfirmation } from "../../composables/useConfirmation"
import * as skillService from "../../services/skillService"

const VALUES = Array.from({ length: 10 }, (_, index) => ({ label: String(index + 1), value: index + 1 }))

const { t } = useI18n()
const route = useRoute()
const { abbreviatedDatetime } = useFormatDate()
const { requireConfirmation } = useConfirmation()
const { showSuccessNotification, showErrorNotification } = useNotification()

const data = ref(null)
const forms = ref({})
const hasError = ref(false)
const isSaving = ref(false)

// Only a path of this site: the address can come from anywhere.
const origin = computed(() => {
  const value = String(route.query.origin || "")

  return /^\/(?![/\\])/.test(value) ? value : ""
})

function shareLinks(badge) {
  const url = encodeURIComponent(`${window.location.origin}/badge/${badge.id}`)

  return [
    { name: "Facebook", icon: "mdi-facebook", url: `https://www.facebook.com/sharer.php?u=${url}` },
    {
      name: "X",
      icon: "mdi-twitter",
      url: `https://twitter.com/intent/tweet?url=${url}&text=${encodeURIComponent(data.value.skill.title)}`,
    },
  ]
}

async function load() {
  hasError.value = false
  try {
    const result = await skillService.getIssuedBadges(route.params)
    forms.value = Object.fromEntries(
      result.badges.map(({ id, levelId }) => [id, { level: levelId || null, text: "", value: null }]),
    )
    data.value = result
  } catch (error) {
    console.error("[IssuedBadges] Failed to load the badge", error)
    data.value = null
    hasError.value = true
  }
}

async function save(action, message, after = load) {
  isSaving.value = true
  try {
    await action()
    showSuccessNotification(message)
    await after()
  } catch (error) {
    showErrorNotification(error)
  } finally {
    isSaving.value = false
  }
}

const saveLevel = ({ id }) => save(() => skillService.setBadgeLevel(id, forms.value[id].level), t("Saved"))

const saveComment = ({ id }) =>
  save(() => skillService.addBadgeComment(id, forms.value[id].text, forms.value[id].value), t("Added"))

function confirmRemoval() {
  const userId = data.value.user.id

  requireConfirmation({
    title: t("Remove"),
    message: t("Are you sure?"),
    accept: () =>
      save(
        () => skillService.updateAssignment(userId, { action: "remove", skillId: data.value.skill.id }),
        t("Removed"),
        // The badge is no longer here: back to where the user came from.
        () => window.location.assign(origin.value || `/reporting/learners/${userId}`),
      ),
  })
}

watch(() => route.path, load, { immediate: true })
</script>
