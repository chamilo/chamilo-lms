<script setup>
import { computed, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"

import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCard from "../../components/basecomponents/BaseCard.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTextArea from "../../components/basecomponents/BaseTextArea.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useNotification } from "../../composables/notification"
import { useConfirmation } from "../../composables/useConfirmation"
import * as skillService from "../../services/skillService"

const { t } = useI18n()
const route = useRoute()
const { showErrorNotification, showSuccessNotification } = useNotification()
const { requireConfirmation } = useConfirmation()

const userId = computed(() => Number(route.params.userId || 0))

const loading = ref(false)
const saving = ref(false)
const context = ref(null)
const initialSkillId = Number(route.query.skillId || 0)
const skillId = ref(initialSkillId > 0 ? initialSkillId : null)
const acquiredLevelId = ref(null)
const argumentation = ref("")

const selectedAssignment = computed(() => context.value?.assignment || null)
const canRemove = computed(() => selectedAssignment.value?.canRemove === true)
const alreadyAcquired = computed(() => selectedAssignment.value?.acquired === true)
// A structural skill is still selectable in the cascading selects, to reach its children.
const notAcquirable = computed(() => Boolean(skillId.value) && context.value?.selectedSkill?.acquirable === false)
const argumentationLength = computed(() => argumentation.value.trim().length)
const argumentationInvalid = computed(
  () => Boolean(skillId.value) && !loading.value && !alreadyAcquired.value && argumentationLength.value < 10,
)
const argumentationLabel = computed(() => `${t("Argumentation")} * · ${t("minimum")} 10`)
const argumentationErrorText = computed(
  () => `${t("Required field")} · ${t("minimum")}: ${argumentationLength.value}/10`,
)

async function loadContext(selectedSkillId = null) {
  loading.value = true

  try {
    context.value = await skillService.getAssignmentContext(userId.value, selectedSkillId)

    const assignment = context.value?.assignment
    if (selectedSkillId && assignment) {
      argumentation.value = assignment.argumentation || ""
      acquiredLevelId.value = assignment.acquiredLevelId || null
    } else if (selectedSkillId) {
      argumentation.value = ""
      acquiredLevelId.value = null
    }
  } catch (error) {
    showErrorNotification(error)
  } finally {
    loading.value = false
  }
}

// Choosing a skill at one level replaces the selects below it with the children of that skill.
// Clearing it falls back to the skill selected at the level above.
function selectSkillLevel(index, value) {
  skillId.value = value || context.value?.skillLevels?.[index - 1]?.value || null
}

// With addAnother, the form is left ready for another skill, as the "Save and add new item" button of the legacy page.
async function save(addAnother = false) {
  if (!skillId.value || argumentationInvalid.value || alreadyAcquired.value) {
    return
  }

  saving.value = true

  try {
    const { bossesNotified } = await skillService.updateAssignment(userId.value, {
      action: "assign",
      skillId: Number(skillId.value),
      acquiredLevelId: Number(acquiredLevelId.value || 0),
      argumentation: argumentation.value.trim(),
    })

    showSuccessNotification(t("Saved."))
    if (bossesNotified) {
      showSuccessNotification(t("Message Sent"))
    }
    if (addAnother) {
      // The watcher empties the rest of the form.
      skillId.value = null
    } else {
      await loadContext(Number(skillId.value))
    }
  } catch (error) {
    showErrorNotification(error)
  } finally {
    saving.value = false
  }
}

function remove() {
  if (!canRemove.value || !skillId.value) {
    return
  }

  requireConfirmation({
    title: t("Remove"),
    message: t("Are you sure?"),
    async accept() {
      saving.value = true

      try {
        await skillService.updateAssignment(userId.value, {
          action: "remove",
          skillId: Number(skillId.value),
        })

        showSuccessNotification(t("Saved."))
        await loadContext(Number(skillId.value))
      } catch (error) {
        showErrorNotification(error)
      } finally {
        saving.value = false
      }
    },
  })
}

watch(
  skillId,
  async (value) => {
    if (!value) {
      argumentation.value = ""
      acquiredLevelId.value = null
      await loadContext()

      return
    }

    await loadContext(Number(value))
  },
  { immediate: true },
)
</script>

<template>
  <div class="flex flex-col gap-6">
    <div class="flex items-center gap-3">
      <BaseButton
        :label="t('Back')"
        icon="back"
        only-icon
        type="primary"
        :route="{ name: 'GlobalReportingLearnerDetail', params: { userId } }"
      />
      <SectionHeader :title="t('Assign skill')" />
    </div>

    <BaseCard v-if="context?.user">
      <template #title>
        {{ context.user.fullName }}
      </template>

      <div class="flex flex-col gap-5">
        <template v-if="context.subskillAutoload">
          <BaseSelect
            v-for="(level, index) in context.skillLevels"
            :id="`skill-assignment-${level.name}`"
            :key="`${level.name}-${level.value}`"
            :disabled="loading || saving"
            :label="level.label"
            :model-value="level.value"
            :name="level.name"
            :options="level.options"
            :required="0 === index"
            :show-required-marker="0 === index"
            allow-clear
            @update:model-value="selectSkillLevel(index, $event)"
          />
        </template>
        <BaseSelect
          v-else
          id="skill-assignment-skill"
          v-model="skillId"
          :disabled="loading || saving"
          :label="t('Skill')"
          :options="context.skillOptions || []"
          allow-clear
          name="skillId"
          required
          show-required-marker
        />

        <div
          v-if="selectedAssignment?.acquired"
          class="rounded-lg border border-gray-25 bg-gray-10 p-4"
        >
          <div class="font-semibold">
            {{ t("Skill acquired") }}
          </div>
          <div v-if="selectedAssignment.sourceName">
            {{ selectedAssignment.sourceName }}
          </div>
        </div>

        <div
          v-if="notAcquirable"
          class="rounded-lg border border-gray-25 bg-gray-10 p-4"
        >
          {{ t("This skill cannot be acquired") }}
        </div>

        <BaseSelect
          v-if="skillId && !notAcquirable && context.showLevels"
          id="skill-assignment-level"
          v-model="acquiredLevelId"
          :disabled="loading || saving || alreadyAcquired"
          :label="t('Level acquired')"
          :options="context.levelOptions || []"
          allow-clear
          name="acquiredLevelId"
        />

        <BaseTextArea
          v-if="skillId && !notAcquirable"
          id="skill-assignment-argumentation"
          v-model="argumentation"
          :disabled="loading || saving || alreadyAcquired"
          :error-text="argumentationErrorText"
          :is-invalid="argumentationInvalid"
          :label="argumentationLabel"
          name="argumentation"
          rows="6"
        />

        <div
          v-if="skillId && !notAcquirable"
          class="flex flex-wrap gap-3"
        >
          <BaseButton
            :disabled="loading || saving || alreadyAcquired || argumentationInvalid"
            :label="t('Save')"
            icon="check"
            type="primary"
            @click="save()"
          />

          <BaseButton
            :disabled="loading || saving || alreadyAcquired || argumentationInvalid"
            :label="t('Save and add new item')"
            icon="plus"
            type="secondary"
            @click="save(true)"
          />

          <BaseButton
            v-if="canRemove"
            :disabled="loading || saving"
            :label="t('Remove')"
            icon="delete"
            type="danger"
            @click="remove"
          />
        </div>
      </div>
    </BaseCard>
  </div>
</template>
