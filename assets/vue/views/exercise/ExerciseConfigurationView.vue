<template>
  <section class="space-y-5">
    <div class="flex flex-wrap items-center gap-1 rounded-xl border border-gray-20 bg-white px-2 py-1 shadow-sm w-fit">
      <BaseButton
        :label="backButtonLabel"
        :route="
          learningPathContext
            ? learningPathBackRoute
            : { name: 'ExerciseList', params: route.params, query: getContextParams() }
        "
        icon="back"
        only-icon
        size="small"
        type="primary-text"
      />
      <BaseButton
        v-if="isEditMode"
        :label="t('Edit questions')"
        :route="questionsRoute"
        icon="edit"
        only-icon
        size="small"
        type="secondary-text"
      />
    </div>

    <div class="border-b border-gray-20" />

    <div
      v-if="isLoading"
      class="rounded-xl border border-gray-20 bg-white p-4 text-sm text-gray-90 shadow-sm"
    >
      {{ t("Loading") }}
    </div>

    <form
      v-if="!isLoading"
      class="space-y-5"
      @submit.prevent="saveConfiguration"
    >
      <h1 class="text-2xl font-semibold text-gray-90">
        {{ isEditMode ? t("Edit test") : t("Create a new test") }}
      </h1>

      <BaseMessage
        v-if="!isEditMode && settings.showBuyCoursesUpgradeCta"
        type="info"
      >
        {{ t("Tired of writing questions?") }}
        <a
          class="font-semibold underline"
          href="/resources/courses/new"
        >
          {{ t("Upgrade your plan") }}
        </a>
        {{ t("to a pro plan to get help from an AI to generate quality questions for you.") }}
      </BaseMessage>

      <div class="border-b border-gray-20" />

      <BaseInputTextWithVuelidate
        id="exercise-title"
        v-model="form.title"
        :label="t('Test name')"
        :vuelidate-property="formValidation.title"
        name="title"
      />

      <BaseAdvancedSettingsButton v-model="showAdvancedSettings">
        <div class="space-y-6">
          <section class="space-y-3">
            <h2 class="text-base font-semibold text-gray-90">{{ t("Context") }}</h2>
            <BaseTinyEditor
              editor-id="exercise-description"
              v-model="form.description"
              :editor-config="mainEditorConfig"
              :full-page="false"
              :title="t('Give a context to the test')"
            />
          </section>

          <section class="space-y-4">
            <h2 class="text-base font-semibold text-gray-90">{{ t("Feedback and results") }}</h2>

            <div class="grid gap-6 xl:grid-cols-2">
              <FieldGroup :title="t('Feedback')">
                <RadioChoice
                  v-for="option in feedbackOptions"
                  :key="`feedback-${option.value}`"
                  v-model="form.feedbackType"
                  name="feedbackType"
                  :option="option"
                />
                <p class="mt-2 text-xs text-primary">
                  {{
                    t(
                      "How should we show the feedback/comment for each question? This option defines how it will be shown to the learner when taking the test.",
                    )
                  }}
                </p>
              </FieldGroup>

              <FieldGroup :title="t('Show score to learner')">
                <RadioChoice
                  v-for="option in resultOptions"
                  :key="`result-${option.value}`"
                  v-model="form.resultsDisabled"
                  name="resultsDisabled"
                  :option="option"
                />
              </FieldGroup>
            </div>

            <FieldGroup
              v-if="settings.allowQuizResultsPageConfig"
              :title="t('Results page configuration')"
            >
              <div class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                <BaseCheckbox
                  id="exercise-hide-expected-answers"
                  v-model="form.pageResultConfiguration.hideExpectedAnswers"
                  :label="t('Hide expected answers column')"
                  name="hideExpectedAnswers"
                />
                <BaseCheckbox
                  id="exercise-hide-total-score"
                  v-model="form.pageResultConfiguration.hideTotalScore"
                  :label="t('Hide total score')"
                  name="hideTotalScore"
                />
                <BaseCheckbox
                  id="exercise-hide-question-score"
                  v-model="form.pageResultConfiguration.hideQuestionScore"
                  :label="t('Hide question score')"
                  name="hideQuestionScore"
                />
                <BaseCheckbox
                  id="exercise-hide-category-table"
                  v-model="form.pageResultConfiguration.hideCategoryTable"
                  :label="t('Hide category table')"
                  name="hideCategoryTable"
                />
                <BaseCheckbox
                  id="exercise-hide-correct-answered-questions"
                  v-model="form.pageResultConfiguration.hideCorrectAnsweredQuestions"
                  :label="t('Hide correct answered questions')"
                  name="hideCorrectAnsweredQuestions"
                />
              </div>
            </FieldGroup>
          </section>

          <section class="space-y-4">
            <h2 class="text-base font-semibold text-gray-90">{{ t("Questions behavior") }}</h2>

            <div class="grid gap-6 xl:grid-cols-2">
              <FieldGroup :title="t('Questions per page')">
                <RadioChoice
                  v-for="option in typeOptions"
                  :key="`type-${option.value}`"
                  v-model="form.type"
                  name="type"
                  :option="option"
                />
              </FieldGroup>

              <div class="space-y-4">
                <BaseSelect
                  id="exercise-question-selection-type"
                  v-model="form.questionSelectionType"
                  :label="t('Question selection type')"
                  name="questionSelectionType"
                  :options="questionSelectionTypeOptions"
                  option-label="label"
                  option-value="value"
                />

                <BaseInputNumber
                  v-if="showRandomQuestionCount"
                  id="exercise-random"
                  v-model="form.random"
                  :disabled="isFieldLocked('random')"
                  :help-text="
                    t('Use 0 to keep all available questions. Use -1 where all available questions are allowed.')
                  "
                  :label="t('Random questions')"
                  name="random"
                  :min="-1"
                />

                <BaseSelect
                  v-if="showRandomByCategoryOptions"
                  id="exercise-random-by-category"
                  v-model="form.randomByCategory"
                  :label="t('Random by category')"
                  name="randomByCategory"
                  :options="randomByCategoryOptions"
                  option-label="label"
                  option-value="value"
                />
              </div>
            </div>

            <div
              v-if="showCategorySelectionOptions || showCategoryDestinations"
              class="space-y-3 rounded-lg border border-gray-20 bg-gray-5 p-3"
            >
              <div class="flex flex-col gap-1 md:flex-row md:items-center md:justify-between">
                <h3 class="text-sm font-semibold text-gray-90">{{ t("Question categories matrix") }}</h3>
                <p class="text-xs text-gray-50">{{ t("-1 = All questions will be selected.") }}</p>
              </div>

              <BaseMessage
                v-if="hasCategoryMatrixWarning"
                type="warning"
              >
                {{ t("Make sure you have enough questions in your categories.") }}
              </BaseMessage>

              <div
                v-if="form.categoryMatrix.length"
                class="overflow-x-auto"
              >
                <table class="min-w-full divide-y divide-gray-20 text-sm">
                  <thead>
                    <tr class="text-start text-xs font-semibold uppercase tracking-wide text-gray-50">
                      <th class="px-3 py-2">{{ t("Categories") }}</th>
                      <th class="px-3 py-2">{{ t("Available questions") }}</th>
                      <th class="px-3 py-2">{{ t("Number of questions") }}</th>
                      <th
                        v-if="showCategoryDestinations"
                        class="px-3 py-2"
                      >
                        {{ t("Category destinations") }}
                      </th>
                    </tr>
                  </thead>
                  <tbody class="divide-y divide-gray-20 bg-white">
                    <tr
                      v-for="row in form.categoryMatrix"
                      :key="`category-matrix-${row.categoryId}`"
                    >
                      <td class="px-3 py-2 font-medium text-gray-90">
                        {{ row.categoryId === 0 ? t("No category") : row.title }}
                      </td>
                      <td class="px-3 py-2 text-gray-90">{{ row.availableQuestions }}</td>
                      <td class="px-3 py-2">
                        <BaseInputNumber
                          :id="`exercise-category-matrix-${row.categoryId}`"
                          v-model="row.countQuestions"
                          class="max-w-32"
                          :label="t('Number of questions')"
                          :name="`categoryMatrix[${row.categoryId}]`"
                          :min="-1"
                        />
                      </td>
                      <td
                        v-if="showCategoryDestinations"
                        class="min-w-[520px] px-3 py-2"
                      >
                        <div class="space-y-3">
                          <div
                            v-for="(rule, ruleIndex) in row.destinationRules"
                            :key="`category-destination-${row.categoryId}-${ruleIndex}`"
                            class="grid gap-2 rounded-lg border border-gray-20 bg-white p-2 md:grid-cols-[140px_1fr_auto] md:items-end"
                          >
                            <BaseInputNumber
                              :id="`exercise-category-destination-threshold-${row.categoryId}-${ruleIndex}`"
                              v-model="rule.threshold"
                              :label="t('Maximum score (%)')"
                              :name="`categoryDestinations[${row.categoryId}][${ruleIndex}][threshold]`"
                              :min="0"
                              :max="100"
                            />
                            <BaseSelect
                              :id="`exercise-category-destination-target-${row.categoryId}-${ruleIndex}`"
                              v-model="rule.categoryId"
                              :label="t('Go to')"
                              :name="`categoryDestinations[${row.categoryId}][${ruleIndex}][categoryId]`"
                              :options="destinationCategoryOptions(row)"
                              option-label="label"
                              option-value="value"
                            />
                            <BaseButton
                              :label="t('Remove destination')"
                              icon="delete"
                              only-icon
                              size="small"
                              type="danger-text"
                              @click="removeCategoryDestinationRule(row, ruleIndex)"
                            />
                          </div>

                          <BaseButton
                            :label="t('Add destination')"
                            icon="add"
                            size="small"
                            type="secondary"
                            @click="addCategoryDestinationRule(row)"
                          />

                          <p class="text-xs text-gray-50">
                            {{
                              t(
                                "Rules are evaluated by score percentage in ascending order. Select Finish exercise to end the test.",
                              )
                            }}
                          </p>
                        </div>
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>

              <p
                v-else
                class="text-sm text-gray-50"
              >
                {{ t("No question categories are available for this exercise yet.") }}
              </p>
            </div>

            <div class="grid gap-6 md:grid-cols-2 xl:grid-cols-3">
              <FieldGroup :title="t('Shuffle answers')">
                <RadioChoice
                  v-for="option in booleanOptions"
                  :key="`random-answers-${option.booleanValue}`"
                  v-model="form.randomAnswers"
                  name="randomAnswers"
                  :option="option"
                  value-key="booleanValue"
                />
              </FieldGroup>

              <FieldGroup :title="t('Display questions category')">
                <RadioChoice
                  v-for="option in booleanOptions"
                  :key="`display-category-${option.booleanValue}`"
                  v-model="form.displayCategoryName"
                  name="displayCategoryName"
                  :option="option"
                  value-key="booleanValue"
                />
              </FieldGroup>

              <FieldGroup :title="t('Hide question title')">
                <RadioChoice
                  v-for="option in booleanOptions"
                  :key="`hide-question-title-${option.booleanValue}`"
                  v-model="form.hideQuestionTitle"
                  name="hideQuestionTitle"
                  :option="option"
                  value-key="booleanValue"
                />
              </FieldGroup>

              <FieldGroup :title="t('Hide question type')">
                <RadioChoice
                  v-for="option in booleanOptions"
                  :key="`hide-question-type-${option.booleanValue}`"
                  v-model="form.hideQuestionType"
                  name="hideQuestionType"
                  :option="option"
                  value-key="booleanValue"
                />
              </FieldGroup>
            </div>

            <div class="grid gap-6 md:grid-cols-2 xl:grid-cols-3">
              <BaseCheckbox
                v-if="settings.allowShowPreviousButtonSetting"
                id="exercise-show-previous-button"
                v-model="form.showPreviousButton"
                :label="t('Show previous button')"
                name="showPreviousButton"
              />
              <BaseCheckbox
                v-if="settings.allowHideQuestionNumberSetting"
                id="exercise-hide-question-number"
                v-model="form.hideQuestionNumber"
                :label="t('Hide question number')"
                name="hideQuestionNumber"
              />
              <BaseCheckbox
                id="exercise-show-question-max-score"
                v-model="form.showQuestionMaxScore"
                :label="t('Show maximum score per question during the test')"
                name="showQuestionMaxScore"
              />
              <BaseCheckbox
                id="exercise-auto-launch"
                v-model="form.autoLaunch"
                :label="t('Auto-launch')"
                name="autoLaunch"
              />
            </div>
          </section>

          <section class="space-y-4">
            <h2 class="text-base font-semibold text-gray-90">{{ t("Attempts and timing") }}</h2>

            <p
              v-if="effectiveLockedFields.length"
              class="text-sm text-gray-50"
            >
              {{ t("Some options are locked after the exercise has been created.") }}
            </p>

            <div class="grid gap-6 md:grid-cols-2 xl:grid-cols-3">
              <BaseInputNumber
                id="exercise-max-attempt"
                v-model="form.maxAttempt"
                :disabled="isFieldLocked('maxAttempt')"
                :label="t('Max number of attempts')"
                name="maxAttempt"
                :min="0"
              />

              <BaseCheckbox
                id="exercise-enable-start-time"
                v-model="form.enableStartTime"
                :label="t('Enable start time')"
                name="enableStartTime"
              />

              <BaseCheckbox
                id="exercise-enable-end-time"
                v-model="form.enableEndTime"
                :label="t('Enable end time')"
                name="enableEndTime"
              />
            </div>

            <div class="grid gap-6 md:grid-cols-2">
              <BaseCalendar
                v-if="form.enableStartTime"
                id="exercise-start-time"
                v-model="form.startTime"
                :label="t('Available from')"
                show-time
              />

              <BaseCalendar
                v-if="form.enableEndTime"
                id="exercise-end-time"
                v-model="form.endTime"
                :label="t('Until')"
                show-time
              />
            </div>

            <div class="grid gap-6 md:grid-cols-2 xl:grid-cols-3">
              <BaseCheckbox
                id="exercise-propagate-negative-results"
                v-model="form.propagateNeg"
                :disabled="isFieldLocked('propagateNeg')"
                :label="t('Propagate negative results between questions')"
                name="propagateNeg"
              />

              <BaseSelect
                id="exercise-save-correct-answers"
                v-model="form.saveCorrectAnswers"
                :label="t('Save answers')"
                name="saveCorrectAnswers"
                :options="saveCorrectAnswerOptions"
                option-label="label"
                option-value="value"
              />

              <BaseCheckbox
                id="exercise-review-answers"
                v-model="form.reviewAnswers"
                :disabled="isFieldLocked('reviewAnswers')"
                :label="t('Review my answers')"
                name="reviewAnswers"
              />

              <BaseCheckbox
                id="exercise-enable-time-control"
                v-model="form.enableTimeControl"
                :disabled="isFieldLocked('enableTimeControl')"
                :label="t('Enable time control')"
                name="enableTimeControl"
              />

              <BaseInputNumber
                v-if="form.enableTimeControl"
                id="exercise-expired-time"
                v-model="form.expiredTime"
                :disabled="isFieldLocked('expiredTime')"
                :help-text="t('This value is stored as total duration in minutes.')"
                :label="t('Total duration in minutes of the test')"
                name="expiredTime"
                :min="0"
              />

              <BaseCheckbox
                id="exercise-prevent-backwards"
                v-model="form.preventBackwards"
                :label="t('Prevent moving backwards between questions')"
                name="preventBackwards"
              />
            </div>

            <div
              v-if="settings.allowFinalExamAccessRule"
              id="exercise-final-exam-access-rule"
              class="space-y-3 rounded-lg border border-gray-20 bg-gray-5 p-3"
            >
              <h3 class="text-sm font-semibold text-gray-90">{{ t("Access conditions") }}</h3>
              <p class="text-sm text-gray-50">
                {{
                  t("The learner can only start the test once these conditions are met. Teachers are not concerned.")
                }}
              </p>
              <div class="grid gap-6 md:grid-cols-2">
                <BaseInputNumber
                  id="exercise-final-exam-minimum-minutes"
                  v-model="form.finalExamAccessRule.minimumMinutes"
                  :help-text="t('Time spent in the course, as the course reports count it. 0 sets no minimum.')"
                  :label="t('Minimum time in the course before starting the test (in minutes)')"
                  name="finalExamMinimumMinutes"
                  :disabled="form.finalExamAccessRule.editJson"
                  :min="0"
                />
                <BaseSelect
                  id="exercise-final-exam-user-identifier-field"
                  v-model="form.finalExamAccessRule.userIdentifierFieldVariable"
                  :label="t('Profile field required before starting the test')"
                  :options="finalExamUserIdentifierFieldOptions"
                  :disabled="form.finalExamAccessRule.editJson"
                  hast-empty-value
                  name="finalExamUserIdentifierField"
                  option-label="label"
                  option-value="value"
                />
              </div>
              <template v-if="form.finalExamAccessRule.userIdentifierFieldVariable">
                <BaseCheckbox
                  id="exercise-final-exam-allow-opt-out"
                  v-model="form.finalExamAccessRule.allowUserIdentifierOptOut"
                  :disabled="form.finalExamAccessRule.editJson"
                  :label="t('The learner can choose not to fill in this field')"
                  name="finalExamAllowOptOut"
                />
                <BaseInputText
                  v-if="form.finalExamAccessRule.allowUserIdentifierOptOut"
                  id="exercise-final-exam-opt-out-prompt"
                  v-model="form.finalExamAccessRule.userIdentifierOptOutPrompt"
                  :disabled="form.finalExamAccessRule.editJson"
                  :help-text="
                    t('Question asked to the learner, answered with Yes or No. No starts the test without the field.')
                  "
                  :label="t('Question asked before filling in the field')"
                />
              </template>
              <BaseTextAreaWithVuelidate
                id="exercise-final-exam-json"
                v-model="finalExamAccessRuleJson"
                :label="t('Access conditions in JSON')"
                :vuelidate-property="formValidation.finalExamAccessRule.json"
                :readonly="!form.finalExamAccessRule.editJson"
                class="font-mono text-sm"
                name="finalExamAccessRuleJson"
                rows="8"
              />
              <p
                v-if="finalExamStoredRuleInvalid && !form.finalExamAccessRule.editJson"
                class="text-sm text-warning"
              >
                {{ t("The saved JSON is invalid. Edit it, or save the fields above to replace it.") }}
              </p>
              <BaseCheckbox
                id="exercise-final-exam-edit-json"
                :model-value="form.finalExamAccessRule.editJson"
                :label="t('Edit the JSON')"
                name="finalExamEditJson"
                @update:model-value="setFinalExamJsonEdition"
              />
            </div>
          </section>

          <section class="space-y-4">
            <h2 class="text-base font-semibold text-gray-90">{{ t("Score and final messages") }}</h2>

            <BaseInputNumber
              id="exercise-pass-percentage"
              v-model="form.passPercentage"
              :label="t('Pass percentage')"
              name="passPercentage"
              :max="100"
              :min="0"
            />
            <p class="-mt-3 text-sm text-gray-50">%</p>

            <div
              v-if="gradebookCategoryOptions.length > 0"
              class="space-y-3 rounded-lg border border-gray-20 bg-gray-5 p-3"
            >
              <h3 class="text-sm font-semibold text-gray-90">{{ t("Assessment") }}</h3>
              <BaseCheckbox
                id="exercise-add-to-gradebook"
                v-model="form.addToGradebook"
                :label="t('Add this test to the assessment tool')"
                name="addToGradebook"
              />
              <div
                v-if="form.addToGradebook"
                class="grid gap-4 md:grid-cols-3"
              >
                <BaseSelect
                  v-if="gradebookCategoryOptions.length > 1"
                  id="exercise-gradebook-category"
                  v-model="form.gradebookCategoryId"
                  :label="t('Assessment')"
                  name="gradebookCategoryId"
                  :options="gradebookCategoryOptions"
                  option-label="label"
                  option-value="value"
                />
                <BaseInputNumber
                  id="exercise-gradebook-weight"
                  v-model="form.gradebookWeight"
                  :label="t('Weight')"
                  name="gradebookWeight"
                  :min="0"
                />
                <BaseCheckbox
                  id="exercise-gradebook-visible"
                  v-model="form.gradebookVisible"
                  :label="t('Visible')"
                  name="gradebookVisible"
                />
              </div>
            </div>

            <BaseTinyEditor
              editor-id="exercise-text-when-finished"
              v-model="form.textWhenFinished"
              :editor-config="messageEditorConfig"
              :full-page="false"
              :title="
                t('Text appearing at the end of the test when the user has succeeded or if no pass percentage was set.')
              "
            />

            <BaseTinyEditor
              editor-id="exercise-text-when-finished-failure"
              v-model="form.textWhenFinishedFailure"
              :editor-config="messageEditorConfig"
              :full-page="false"
              :title="t('Text appearing at the end of the test when the user has failed.')"
            />
          </section>

          <section class="space-y-4">
            <h2 class="text-base font-semibold text-gray-90">{{ t("Extra settings") }}</h2>

            <div
              v-if="
                (settings.allowExerciseCategories && categoryOptions.length > 1) ||
                (resourceLanguageEnabled && languageOptions.length > 0)
              "
              class="space-y-3 rounded-lg border border-gray-20 bg-gray-5 p-3"
            >
              <div class="space-y-1">
                <h3 class="text-sm font-semibold text-gray-90">{{ t("Classification") }}</h3>
                <p class="text-xs text-gray-90">
                  {{ t("Use these fields to classify the exercise independently from its display options.") }}
                </p>
              </div>

              <div class="grid gap-6 md:grid-cols-2">
                <BaseSelect
                  v-if="settings.allowExerciseCategories && categoryOptions.length > 1"
                  id="exercise-category"
                  v-model="form.categoryId"
                  :label="t('Category')"
                  name="categoryId"
                  :options="categoryOptions"
                  option-label="label"
                  option-value="value"
                />

                <div
                  v-if="resourceLanguageEnabled && languageOptions.length > 0"
                  class="space-y-2"
                >
                  <ResourceLanguageSelector
                    id="exercise-language"
                    v-model="form.language"
                    name="language"
                    :options="languageOptions"
                    :hide-when-single-language="false"
                  />
                  <p class="text-xs text-gray-90">
                    {{
                      t(
                        "Identifies the language of this exercise as resource metadata. It does not enable search indexing by itself.",
                      )
                    }}
                  </p>
                </div>
              </div>
            </div>

            <div class="space-y-3 rounded-lg border border-gray-20 bg-gray-5 p-3">
              <h3 class="text-sm font-semibold text-gray-90">{{ t("Display and learning path") }}</h3>

              <div class="grid gap-6 md:grid-cols-2">
                <BaseCheckbox
                  id="exercise-hide-attempts-table"
                  v-model="form.hideAttemptsTable"
                  :label="t('Hide attempts table on start page')"
                  name="hideAttemptsTable"
                />

                <BaseCheckbox
                  id="exercise-allow-question-feedback-reports"
                  v-model="form.allowQuestionFeedbackReports"
                  :label="t('Allow learners to report issues in questions')"
                  name="allowQuestionFeedbackReports"
                />

                <BaseCheckbox
                  v-if="isEditMode"
                  id="exercise-update-title-in-learning-paths"
                  v-model="form.updateTitleInLearningPaths"
                  :label="t('Update this title in learning paths')"
                  name="updateTitleInLearningPaths"
                />
              </div>
            </div>

            <div
              v-if="skillOptions.length || extraFieldDefinitions.length"
              class="space-y-2"
            >
              <BaseButton
                :icon="showMetadata ? 'chevron-down' : 'chevron-right'"
                :label="t('Metadata')"
                type="primary-text"
                @click="showMetadata = !showMetadata"
              />
              <p class="text-xs text-gray-90">
                {{
                  t(
                    "Metadata contains skills and additional fields configured for exercises. It is optional and remains hidden until opened.",
                  )
                }}
              </p>
            </div>

            <div
              v-if="skillOptions.length || extraFieldDefinitions.length"
              v-show="showMetadata"
              class="space-y-4 rounded-lg border border-gray-20 bg-gray-5 p-3"
            >
              <h3 class="text-sm font-semibold text-gray-90">{{ t("Metadata") }}</h3>

              <BaseMultiSelect
                v-if="skillOptions.length"
                v-model="form.skillIds"
                input-id="exercise-skills"
                :label="t('Skills')"
                :options="skillOptions"
                option-label="label"
                option-value="value"
              />

              <div
                v-if="extraFieldDefinitions.length"
                class="grid gap-4 md:grid-cols-2"
              >
                <template
                  v-for="field in extraFieldDefinitions"
                  :key="`exercise-extra-field-${field.variable}`"
                >
                  <BaseTextArea
                    v-if="isExtraTextAreaField(field)"
                    :id="`exercise-extra-${field.variable}`"
                    v-model="form.extraFieldValues[field.variable]"
                    :label="field.label"
                    :name="`extra_${field.variable}`"
                    rows="4"
                  />

                  <BaseMultiSelect
                    v-else-if="isExtraMultiChoiceField(field)"
                    v-model="form.extraFieldValues[field.variable]"
                    :input-id="`exercise-extra-${field.variable}`"
                    :label="field.label"
                    :options="field.options"
                    option-label="label"
                    option-value="value"
                  />

                  <BaseSelect
                    v-else-if="isExtraChoiceField(field)"
                    :id="`exercise-extra-${field.variable}`"
                    v-model="form.extraFieldValues[field.variable]"
                    :label="field.label"
                    :name="`extra_${field.variable}`"
                    :options="field.options"
                    option-label="label"
                    option-value="value"
                  />

                  <BaseCheckbox
                    v-else-if="isExtraCheckboxField(field)"
                    :id="`exercise-extra-${field.variable}`"
                    v-model="form.extraFieldValues[field.variable]"
                    :label="field.label"
                    :name="`extra_${field.variable}`"
                  />

                  <BaseInputText
                    v-else
                    :id="`exercise-extra-${field.variable}`"
                    v-model="form.extraFieldValues[field.variable]"
                    :label="field.label"
                    :name="`extra_${field.variable}`"
                    :type="getExtraFieldInputType(field)"
                  />
                </template>
              </div>
            </div>

            <FieldGroup
              v-if="settings.allowNotificationSettingPerExercise"
              :title="t('E-mail notifications')"
            >
              <div class="grid gap-3 md:grid-cols-2">
                <BaseCheckbox
                  v-for="option in notificationOptions"
                  :id="`exercise-notification-${option.value}`"
                  :key="`notification-${option.value}`"
                  v-model="form.notifications"
                  :label="option.label"
                  :value="option.value"
                  name="notifications[]"
                />
              </div>
            </FieldGroup>
          </section>
        </div>
      </BaseAdvancedSettingsButton>

      <div class="flex flex-col-reverse items-stretch gap-3 pt-4 md:flex-row md:items-center md:justify-end">
        <BaseButton
          :label="learningPathContext ? t('Cancel and return to learning path') : t('Cancel')"
          :route="
            learningPathContext
              ? learningPathBackRoute
              : { name: 'ExerciseList', params: route.params, query: getContextParams() }
          "
          icon="close"
          type="tertiary-alternative"
        />
        <BaseButton
          :is-loading="isSaving"
          :label="t('Proceed to questions')"
          icon="edit"
          :is-submit="true"
          type="success"
        />
      </div>

      <p class="text-xs text-gray-90">* {{ t("Required field") }}</p>
    </form>
  </section>
</template>

<script setup>
import { computed, defineComponent, h, onMounted, reactive, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import useVuelidate from "@vuelidate/core"
import { helpers, required } from "@vuelidate/validators"
import { useNotification } from "../../composables/notification"
import { useRoute, useRouter } from "vue-router"
import BaseAdvancedSettingsButton from "../../components/basecomponents/BaseAdvancedSettingsButton.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCalendar from "../../components/basecomponents/BaseCalendar.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseInputNumber from "../../components/basecomponents/BaseInputNumber.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseInputTextWithVuelidate from "../../components/basecomponents/BaseInputTextWithVuelidate.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import BaseMultiSelect from "../../components/basecomponents/BaseMultiSelect.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTextArea from "../../components/basecomponents/BaseTextArea.vue"
import BaseTextAreaWithVuelidate from "../../components/basecomponents/BaseTextAreaWithVuelidate.vue"
import BaseTinyEditor from "../../components/basecomponents/BaseTinyEditor.vue"
import ResourceLanguageSelector from "../../components/resources/ResourceLanguageSelector.vue"
import { useResourceLanguageVisibility } from "../../composables/useResourceLanguageVisibility"
import exerciseService from "../../services/exerciseService"

const { t } = useI18n()
const { showErrorNotification, showSuccessNotification } = useNotification()
const route = useRoute()
const router = useRouter()
const { resourceLanguageEnabled } = useResourceLanguageVisibility()

const isLoading = ref(false)
const isSaving = ref(false)
const showAdvancedSettings = ref(false)
const showMetadata = ref(false)
const questionsUrl = ref("")
const settings = ref({})
const options = ref({})
const lockedFields = ref([])
const EXTRA_FIELD_TEXTAREA = 2
const EXTRA_FIELD_RADIO = 3
const EXTRA_FIELD_SELECT = 4
const EXTRA_FIELD_SELECT_MULTIPLE = 5
const EXTRA_FIELD_DATE = 6
const EXTRA_FIELD_DATETIME = 7
const EXTRA_FIELD_CHECKBOX = 13
const EXTRA_FIELD_INTEGER = 15
const EXTRA_FIELD_FLOAT = 17

const mainEditorConfig = {
  height: 320,
  menubar: false,
}

const messageEditorConfig = {
  height: 260,
  menubar: false,
}

const FieldGroup = defineComponent({
  name: "FieldGroup",
  props: {
    title: {
      type: String,
      required: true,
    },
  },
  setup(props, { slots }) {
    return () =>
      h("fieldset", { class: "space-y-2" }, [
        h("legend", { class: "mb-2 text-sm font-semibold text-gray-90" }, props.title),
        slots.default?.(),
      ])
  },
})

const RadioChoice = defineComponent({
  name: "RadioChoice",
  props: {
    modelValue: {
      type: [String, Number, Boolean],
      required: true,
    },
    name: {
      type: String,
      required: true,
    },
    option: {
      type: Object,
      required: true,
    },
    valueKey: {
      type: String,
      default: "value",
    },
  },
  emits: ["update:modelValue"],
  setup(props, { emit }) {
    return () => {
      const value = props.option[props.valueKey]
      const id = `exercise-${props.name}-${String(value).replace(/[^a-zA-Z0-9_-]/g, "-")}`

      return h("label", { class: "flex cursor-pointer items-start gap-2 text-sm text-gray-90", for: id }, [
        h("input", {
          id,
          checked: props.modelValue === value,
          class: "mt-0.5",
          name: props.name,
          type: "radio",
          value: String(value),
          onChange: () => emit("update:modelValue", value),
        }),
        h("span", props.option.label),
      ])
    }
  },
})

const form = reactive({
  title: "",
  description: "",
  type: 2,
  categoryId: 0,
  language: "",
  updateTitleInLearningPaths: false,
  skillIds: [],
  extraFieldValues: {},
  extraNotification: "",
  startTime: "",
  endTime: "",
  enableStartTime: false,
  enableEndTime: false,
  duration: 0,
  maxAttempt: 0,
  passPercentage: 0,
  random: 0,
  randomByCategory: 0,
  categoryMatrix: [],
  randomAnswers: false,
  showPreviousButton: true,
  preventBackwards: false,
  hideAttemptsTable: false,
  allowQuestionFeedbackReports: false,
  autoLaunch: false,
  addToGradebook: false,
  gradebookCategoryId: null,
  gradebookWeight: 100,
  gradebookVisible: true,
  notifications: [],
  accessCondition: "",
  finalExamAccessRule: buildFinalExamAccessRule(),
  sound: "",
  feedbackType: 0,
  resultsDisabled: 0,
  questionSelectionType: 1,
  displayCategoryName: true,
  hideQuestionTitle: false,
  hideQuestionType: false,
  showQuestionMaxScore: true,
  hideQuestionNumber: false,
  propagateNeg: false,
  saveCorrectAnswers: 0,
  reviewAnswers: false,
  enableTimeControl: false,
  expiredTime: 0,
  displayChartDegreeCertainty: 0,
  sendEmailChartDegreeCertainty: 0,
  notDisplayBalancePercentageCategorieQuestion: 0,
  displayChartDegreeCertaintyCategory: 0,
  gatherQuestionsCategories: 0,
  pageResultConfiguration: {
    hideExpectedAnswers: false,
    hideTotalScore: false,
    hideQuestionScore: false,
    hideCategoryTable: false,
    hideCorrectAnsweredQuestions: false,
  },
  textWhenFinished: "",
  textWhenFinishedFailure: "",
})
const formValidation = useVuelidate(
  {
    title: { required: helpers.withMessage(t("The title is required."), required) },
    finalExamAccessRule: {
      json: {
        jsonObject: helpers.withMessage(
          t("The JSON of the access conditions must be a JSON object."),
          (value) => !form.finalExamAccessRule.editJson || undefined !== parseFinalExamJson(value),
        ),
      },
    },
  },
  form,
)

const exerciseId = computed(() => Number(getQueryValue(route.params.exerciseId) || 0))
const isEditMode = computed(() => exerciseId.value > 0)
const questionsRoute = computed(() => ({
  name: "ExerciseQuestions",
  params: { ...route.params, exerciseId: exerciseId.value },
  query: getContextParams(),
}))
const learningPathContext = computed(() => isLearningPathContext())
const learningPathBackRoute = computed(() => buildLearningPathBackRoute())
const backButtonLabel = computed(() =>
  learningPathContext.value ? t("Back to learning path") : t("Return to exercises list"),
)
const typeOptions = computed(() => {
  const items = (options.value.typeOptions || []).map((option) => ({
    value: Number(option.value),
    label: t(option.label),
  }))

  if ([1, 3, 4].includes(Number(form.feedbackType))) {
    return items.filter((option) => 2 === option.value)
  }

  return items
})
const categoryOptions = computed(() => [
  { value: 0, label: t("No category") },
  ...(options.value.categoryOptions || []).map((option) => ({
    value: Number(option.value),
    label: option.label,
  })),
])
const finalExamUserIdentifierFieldOptions = computed(() => options.value.finalExamUserIdentifierFieldOptions || [])
// Saved rule, whose keys the fields do not edit are kept, as the server does when saving the fields
const finalExamStoredRule = ref({})
const finalExamStoredRuleInvalid = ref(false)
const finalExamAccessRulePreview = computed(() => {
  const rule = form.finalExamAccessRule
  const minimumMinutes = Math.max(0, Math.trunc(Number(rule.minimumMinutes || 0)))
  const fieldVariable = String(rule.userIdentifierFieldVariable || "").trim()
  if (0 === minimumMinutes && "" === fieldVariable) {
    return ""
  }

  const allowOptOut = "" !== fieldVariable && true === rule.allowUserIdentifierOptOut

  return JSON.stringify(
    {
      ...finalExamStoredRule.value,
      minimum_minutes_before_exam: minimumMinutes,
      user_identifier_field_variable: fieldVariable,
      allow_user_identifier_opt_out: allowOptOut,
      user_identifier_opt_out_prompt: allowOptOut ? String(rule.userIdentifierOptOutPrompt || "").trim() : "",
    },
    null,
    4,
  )
})
const finalExamAccessRuleJson = computed({
  get: () => (form.finalExamAccessRule.editJson ? form.finalExamAccessRule.json : finalExamAccessRulePreview.value),
  set: (value) => {
    if (form.finalExamAccessRule.editJson) {
      form.finalExamAccessRule.json = value
    }
  },
})

const gradebookCategoryOptions = computed(() =>
  (options.value.gradebookCategoryOptions || []).map((option) => ({
    value: Number(option.value),
    label: option.label,
  })),
)
const languageOptions = computed(() =>
  (options.value.languageOptions || []).map((option) => ({
    value: option.value || "",
    label: t(option.label),
  })),
)
const skillOptions = computed(() =>
  (options.value.skillOptions || []).map((option) => ({
    value: Number(option.value),
    label: option.label,
  })),
)
const extraFieldDefinitions = computed(() => normalizeExtraFieldDefinitions(options.value.extraFieldDefinitions || []))
const feedbackOptions = computed(() => mapTranslatedOptions(options.value.feedbackOptions || []))
const resultOptions = computed(() => {
  const items = mapTranslatedOptions(options.value.resultOptions || [])

  if ([1, 3, 4].includes(Number(form.feedbackType))) {
    return items.filter((option) => [0, 1, 2].includes(option.value))
  }

  return items
})
const questionSelectionTypeOptions = computed(() =>
  mapTranslatedOptions(options.value.questionSelectionTypeOptions || []),
)
const randomByCategoryOptions = computed(() => mapTranslatedOptions(options.value.randomByCategoryOptions || []))
const notificationOptions = computed(() => mapTranslatedOptions(options.value.notificationOptions || []))
const saveCorrectAnswerOptions = computed(() => mapTranslatedOptions(options.value.saveCorrectAnswerOptions || []))
const showRandomQuestionCount = computed(() => 2 === Number(form.questionSelectionType))
const showRandomByCategoryOptions = computed(() => showRandomQuestionCount.value && 0 !== Number(form.random))
const showCategorySelectionOptions = computed(() => 3 <= Number(form.questionSelectionType))
const showCategoryDestinations = computed(
  () => Number(form.feedbackType || 0) === 4 && true === settings.value.quizQuestionCategoryDestinations,
)
const hasCategoryMatrixWarning = computed(() =>
  form.categoryMatrix.some((row) => {
    const count = Number(row.countQuestions || 0)
    const available = Number(row.availableQuestions || 0)

    return count > available && -1 !== count
  }),
)
const booleanOptions = computed(() => [
  { booleanValue: true, label: t("Yes") },
  { booleanValue: false, label: t("No") },
])

function destinationCategoryOptions(row) {
  const sourceCategoryId = Number(row?.categoryId || 0)
  const categoryItems = form.categoryMatrix
    .filter((item) => 0 < Number(item.categoryId || 0) && Number(item.categoryId || 0) !== sourceCategoryId)
    .map((item) => ({
      value: Number(item.categoryId),
      label: item.title || t("Untitled"),
    }))

  return [{ value: 0, label: t("Finish exercise") }, ...categoryItems]
}

function addCategoryDestinationRule(row) {
  if (!Array.isArray(row.destinationRules)) {
    row.destinationRules = []
  }

  row.destinationRules.push({
    threshold: 100,
    categoryId: 0,
  })
}

function removeCategoryDestinationRule(row, index) {
  if (!Array.isArray(row.destinationRules)) {
    return
  }

  row.destinationRules.splice(index, 1)
}
const effectiveLockedFields = computed(() => lockedFields.value)

function buildFinalExamAccessRule(rule = {}) {
  return {
    minimumMinutes: Math.max(0, Number(rule?.minimumMinutes || 0)),
    userIdentifierFieldVariable: rule?.userIdentifierFieldVariable || "",
    allowUserIdentifierOptOut: true === rule?.allowUserIdentifierOptOut,
    userIdentifierOptOutPrompt: rule?.userIdentifierOptOutPrompt || "",
    json: rule?.json || "",
    editJson: false,
  }
}

// null for an empty JSON, undefined when it is not a JSON object
function parseFinalExamJson(json) {
  const value = String(json || "").trim()
  if ("" === value) {
    return null
  }

  try {
    const rule = JSON.parse(value)

    return rule && "object" === typeof rule && !Array.isArray(rule) ? rule : undefined
  } catch {
    return undefined
  }
}

function loadFinalExamStoredRule(json) {
  const rule = parseFinalExamJson(json)
  finalExamStoredRuleInvalid.value = undefined === rule
  finalExamStoredRule.value = rule || {}
}

// The JSON starts from what the fields show. Back to the fields, they take the values of a valid
// JSON; an invalid one is dropped.
function setFinalExamJsonEdition(editJson) {
  const rule = form.finalExamAccessRule
  if (editJson) {
    rule.json = finalExamStoredRuleInvalid.value ? rule.json : finalExamAccessRulePreview.value
    rule.editJson = true

    return
  }

  const edited = parseFinalExamJson(rule.json)
  if (undefined !== edited) {
    finalExamStoredRule.value = edited || {}
    finalExamStoredRuleInvalid.value = false
    rule.minimumMinutes = Math.max(0, Math.trunc(Number(edited?.minimum_minutes_before_exam || 0)))
    rule.userIdentifierFieldVariable = String(edited?.user_identifier_field_variable || "")
    rule.allowUserIdentifierOptOut = true === edited?.allow_user_identifier_opt_out
    rule.userIdentifierOptOutPrompt = String(edited?.user_identifier_opt_out_prompt || "")
  }
  rule.editJson = false
}

function mapTranslatedOptions(items) {
  return items.map((option) => ({
    value: Number(option.value),
    label: t(option.label),
  }))
}

function getQueryValue(value) {
  return Array.isArray(value) ? value[0] : value
}

function getContextParams() {
  const params = {
    cid: getQueryValue(route.query.cid),
    sid: getQueryValue(route.query.sid),
    gid: getQueryValue(route.query.gid),
  }

  for (const key of [
    "origin",
    "lp_id",
    "learnpath_id",
    "node",
    "parent",
    "lp_parent_id",
    "lp_item_id",
    "type",
    "returnToLp",
    "gradebook",
    "lpTool",
  ]) {
    const value = getQueryValue(route.query[key])
    if (value !== undefined && value !== null && String(value) !== "") {
      params[key] = value
    }
  }

  return params
}

function isLearningPathContext() {
  const origin = String(getQueryValue(route.query.origin) || "").toLowerCase()
  const returnToLp = String(getQueryValue(route.query.returnToLp) || "").toLowerCase()
  const lpId = Number(getQueryValue(route.query.lp_id) || getQueryValue(route.query.learnpath_id) || 0)

  return lpId > 0 && (origin === "learnpath" || ["1", "true", "yes"].includes(returnToLp))
}

function buildLearningPathBackRoute() {
  const lpId = Number(getQueryValue(route.query.lp_id) || getQueryValue(route.query.learnpath_id) || 0)
  const node = Number(getQueryValue(route.query.node) || route.params.node || 0)
  const query = {}

  for (const key of ["cid", "sid", "gid", "gradebook"]) {
    const value = getQueryValue(route.query[key])
    if (value !== undefined && value !== null && String(value) !== "") {
      query[key] = value
    }
  }

  query.lpTool = String(getQueryValue(route.query.lpTool) || "tests")

  const parentId = Number(getQueryValue(route.query.lp_parent_id) || getQueryValue(route.query.parent) || 0)
  if (parentId > 0) {
    query.parent = parentId
  }

  const lpItemId = Number(getQueryValue(route.query.lp_item_id) || 0)
  if (lpItemId > 0) {
    query.item_id = lpItemId
  }

  return {
    name: "LpBuilder",
    params: { node, lpId },
    query,
  }
}

function fillForm(data) {
  form.title = data.title || ""
  form.description = data.description || ""
  form.type = Number(data.type || 2)
  form.categoryId = Number(data.categoryId || 0)
  form.language = data.language || ""
  form.updateTitleInLearningPaths = false
  form.skillIds = normalizeIdValues(data.skillIds || [])
  form.extraNotification = data.extraNotification || ""
  form.startTime = parseDateTimeValue(data.startTime)
  form.endTime = parseDateTimeValue(data.endTime)
  form.enableStartTime = Boolean(data.startTime)
  form.enableEndTime = Boolean(data.endTime)
  form.duration = Number(data.duration || 0)
  form.maxAttempt = Number(data.maxAttempt ?? 0)
  form.passPercentage = Number(data.passPercentage || 0)
  form.random = Number(data.random || 0)
  form.randomByCategory = Number(data.randomByCategory || 0)
  form.categoryMatrix = normalizeCategoryMatrix(data.categoryMatrix || [])
  form.randomAnswers = true === data.randomAnswers
  form.showPreviousButton = true === data.showPreviousButton
  form.preventBackwards = true === data.preventBackwards
  form.hideAttemptsTable = true === data.hideAttemptsTable
  form.allowQuestionFeedbackReports = true === data.allowQuestionFeedbackReports
  form.autoLaunch = true === data.autoLaunch
  form.addToGradebook = true === data.addToGradebook
  form.gradebookCategoryId = data.gradebookCategoryId ? Number(data.gradebookCategoryId) : null
  form.gradebookWeight = Number(data.gradebookWeight || 100)
  form.gradebookVisible = false !== data.gradebookVisible
  form.notifications = normalizeNotificationValues(data.notifications || [])
  form.accessCondition = data.accessCondition || ""
  form.finalExamAccessRule = buildFinalExamAccessRule(data.finalExamAccessRule)
  loadFinalExamStoredRule(form.finalExamAccessRule.json)
  form.sound = data.sound || ""
  form.feedbackType = Number(data.feedbackType || 0)
  form.resultsDisabled = Number(data.resultsDisabled || 0)
  form.questionSelectionType = Number(data.questionSelectionType || 1)
  form.displayCategoryName = true === data.displayCategoryName
  form.hideQuestionTitle = true === data.hideQuestionTitle
  form.hideQuestionType = true === data.hideQuestionType
  form.showQuestionMaxScore = true === data.showQuestionMaxScore
  form.hideQuestionNumber = true === data.hideQuestionNumber
  form.propagateNeg = true === data.propagateNeg
  form.saveCorrectAnswers = Number(data.saveCorrectAnswers || 0)
  form.reviewAnswers = true === data.reviewAnswers
  form.expiredTime = Number(data.expiredTime || 0)
  form.displayChartDegreeCertainty = Number(data.displayChartDegreeCertainty || 0)
  form.sendEmailChartDegreeCertainty = Number(data.sendEmailChartDegreeCertainty || 0)
  form.notDisplayBalancePercentageCategorieQuestion = Number(data.notDisplayBalancePercentageCategorieQuestion || 0)
  form.displayChartDegreeCertaintyCategory = Number(data.displayChartDegreeCertaintyCategory || 0)
  form.gatherQuestionsCategories = Number(data.gatherQuestionsCategories || 0)
  form.enableTimeControl = 0 < form.expiredTime
  form.pageResultConfiguration = buildPageResultConfiguration(data.pageResultConfiguration || {})
  form.textWhenFinished = data.textWhenFinished || ""
  form.textWhenFinishedFailure = data.textWhenFinishedFailure || ""
  questionsUrl.value = data.questionsUrl || ""
  settings.value = data.settings || {}
  options.value = data.options || {}
  form.extraFieldValues = normalizeExtraFieldValues(data.extraFieldValues || {}, extraFieldDefinitions.value)
  lockedFields.value = Array.isArray(data.lockedFields) ? data.lockedFields : []
}

function parseDateTimeValue(value) {
  if (!value) {
    return null
  }

  if (value instanceof Date) {
    return Number.isNaN(value.getTime()) ? null : value
  }

  const match = String(value).match(/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/)
  if (!match) {
    return null
  }

  const date = new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]), Number(match[4]), Number(match[5]))

  return Number.isNaN(date.getTime()) ? null : date
}

function formatDateTimeValue(value) {
  const date = parseDateTimeValue(value)
  if (!date) {
    return null
  }

  const pad = (part) => String(part).padStart(2, "0")

  return [
    date.getFullYear(),
    "-",
    pad(date.getMonth() + 1),
    "-",
    pad(date.getDate()),
    "T",
    pad(date.getHours()),
    ":",
    pad(date.getMinutes()),
  ].join("")
}

function normalizeIdValues(values) {
  if (!Array.isArray(values)) {
    return []
  }

  return [...new Set(values.map((value) => Number(value)).filter((value) => value > 0))]
}

function normalizeExtraFieldDefinitions(definitions) {
  if (!Array.isArray(definitions)) {
    return []
  }

  return definitions
    .filter((field) => field && field.variable)
    .map((field) => ({
      variable: field.variable,
      label: field.label || field.variable,
      type: Number(field.type || 1),
      defaultValue: field.defaultValue ?? "",
      options: Array.isArray(field.options)
        ? field.options.map((option) => ({
            value: String(option.value ?? ""),
            label: option.label || String(option.value ?? ""),
          }))
        : [],
    }))
}

function normalizeExtraFieldValues(values, definitions) {
  const normalized = {}

  definitions.forEach((field) => {
    const value = values[field.variable] ?? field.defaultValue ?? ""

    if (isExtraMultiChoiceField(field)) {
      normalized[field.variable] = Array.isArray(value)
        ? value.map((item) => String(item)).filter((item) => item !== "")
        : String(value || "")
            .split(";")
            .filter((item) => item !== "")
      return
    }

    if (isExtraCheckboxField(field)) {
      normalized[field.variable] = true === value || "1" === String(value) || "true" === String(value).toLowerCase()
      return
    }

    normalized[field.variable] = value ?? ""
  })

  return normalized
}

function normalizeExtraFieldValuesForPayload() {
  const normalized = {}

  extraFieldDefinitions.value.forEach((field) => {
    const value = form.extraFieldValues[field.variable]

    if (isExtraMultiChoiceField(field)) {
      normalized[field.variable] = Array.isArray(value) ? value : []
      return
    }

    normalized[field.variable] = value ?? ""
  })

  return normalized
}

function isExtraTextAreaField(field) {
  return EXTRA_FIELD_TEXTAREA === Number(field.type)
}

function isExtraChoiceField(field) {
  return [EXTRA_FIELD_RADIO, EXTRA_FIELD_SELECT].includes(Number(field.type))
}

function isExtraMultiChoiceField(field) {
  return (
    EXTRA_FIELD_SELECT_MULTIPLE === Number(field.type) ||
    (EXTRA_FIELD_CHECKBOX === Number(field.type) && field.options.length > 0)
  )
}

function isExtraCheckboxField(field) {
  return EXTRA_FIELD_CHECKBOX === Number(field.type) && 0 === field.options.length
}

function getExtraFieldInputType(field) {
  const type = Number(field.type)

  if (EXTRA_FIELD_INTEGER === type || EXTRA_FIELD_FLOAT === type) {
    return "number"
  }

  if (EXTRA_FIELD_DATE === type) {
    return "date"
  }

  if (EXTRA_FIELD_DATETIME === type) {
    return "datetime-local"
  }

  return "text"
}

function normalizeCategoryMatrix(rows) {
  if (!Array.isArray(rows)) {
    return []
  }

  return rows.map((row) => {
    const destinations = row.destinations || serializeCategoryDestinationRules(row.destinationRules || [])

    return {
      categoryId: Number(row.categoryId || 0),
      title: row.title || t("General"),
      availableQuestions: Number(row.availableQuestions || 0),
      countQuestions: Number(row.countQuestions ?? -1),
      destinations,
      destinationRules: parseCategoryDestinationRules(destinations),
    }
  })
}

function parseCategoryDestinationRules(destinations) {
  if (!destinations || "string" !== typeof destinations) {
    return []
  }

  return destinations
    .split("@@")
    .map((item) => item.trim())
    .filter(Boolean)
    .map((item) => {
      const [threshold, categoryId] = item.split(":")

      return {
        threshold: Math.max(0, Math.min(100, Number(threshold || 0))),
        categoryId: Math.max(0, Number(categoryId || 0)),
      }
    })
    .filter((rule) => Number.isFinite(rule.threshold) && Number.isFinite(rule.categoryId))
}

function serializeCategoryDestinationRules(rules) {
  if (!Array.isArray(rules)) {
    return ""
  }

  return rules
    .map((rule) => ({
      threshold: Math.max(0, Math.min(100, Number(rule.threshold || 0))),
      categoryId: Math.max(0, Number(rule.categoryId || 0)),
    }))
    .filter((rule) => Number.isFinite(rule.threshold) && Number.isFinite(rule.categoryId))
    .sort((left, right) => left.threshold - right.threshold)
    .map((rule) => `${rule.threshold}:${rule.categoryId}`)
    .join("@@")
}

function normalizeNotificationValues(values) {
  if (!Array.isArray(values)) {
    return []
  }

  return [...new Set(values.map((value) => Number(value)).filter((value) => value > 0))]
}

function buildPageResultConfiguration(source) {
  return {
    hideExpectedAnswers: true === source.hideExpectedAnswers,
    hideTotalScore: true === source.hideTotalScore,
    hideQuestionScore: true === source.hideQuestionScore,
    hideCategoryTable: true === source.hideCategoryTable,
    hideCorrectAnsweredQuestions: true === source.hideCorrectAnsweredQuestions,
  }
}

function isFieldLocked(fieldName) {
  return effectiveLockedFields.value.includes(fieldName)
}

function buildPayload() {
  return {
    exerciseId: isEditMode.value ? exerciseId.value : null,
    title: form.title,
    description: form.description,
    type: Number(form.type || 2),
    categoryId: Number(form.categoryId || 0),
    language: form.language || "",
    updateTitleInLearningPaths: form.updateTitleInLearningPaths,
    skillIds: normalizeIdValues(form.skillIds),
    extraFieldValues: normalizeExtraFieldValuesForPayload(),
    extraNotification: form.extraNotification || "",
    startTime: form.enableStartTime ? formatDateTimeValue(form.startTime) : null,
    endTime: form.enableEndTime ? formatDateTimeValue(form.endTime) : null,
    duration: Number(form.duration || 0),
    maxAttempt: Number(form.maxAttempt || 0),
    passPercentage: Number(form.passPercentage || 0),
    random: Number(form.random || 0),
    randomByCategory: Number(form.randomByCategory || 0),
    categoryMatrix: normalizeCategoryMatrix(form.categoryMatrix),
    randomAnswers: form.randomAnswers,
    showPreviousButton: form.showPreviousButton,
    preventBackwards: form.preventBackwards,
    hideAttemptsTable: form.hideAttemptsTable,
    allowQuestionFeedbackReports: form.allowQuestionFeedbackReports,
    autoLaunch: form.autoLaunch,
    addToGradebook: form.addToGradebook,
    gradebookCategoryId: form.addToGradebook
      ? Number(form.gradebookCategoryId || gradebookCategoryOptions.value[0]?.value || 0)
      : null,
    gradebookWeight: Number(form.gradebookWeight || 0),
    gradebookVisible: form.gradebookVisible,
    notifications: normalizeNotificationValues(form.notifications),
    accessCondition: form.accessCondition,
    finalExamAccessRule: {
      minimumMinutes: Math.max(0, Number(form.finalExamAccessRule.minimumMinutes || 0)),
      userIdentifierFieldVariable: form.finalExamAccessRule.userIdentifierFieldVariable || "",
      allowUserIdentifierOptOut: true === form.finalExamAccessRule.allowUserIdentifierOptOut,
      userIdentifierOptOutPrompt: form.finalExamAccessRule.userIdentifierOptOutPrompt || "",
      json: form.finalExamAccessRule.editJson ? form.finalExamAccessRule.json || "" : "",
      editJson: true === form.finalExamAccessRule.editJson,
    },
    sound: form.sound,
    feedbackType: Number(form.feedbackType || 0),
    resultsDisabled: Number(form.resultsDisabled || 0),
    questionSelectionType: Number(form.questionSelectionType || 1),
    displayCategoryName: form.displayCategoryName,
    hideQuestionTitle: form.hideQuestionTitle,
    hideQuestionType: form.hideQuestionType,
    showQuestionMaxScore: form.showQuestionMaxScore,
    hideQuestionNumber: form.hideQuestionNumber,
    propagateNeg: form.propagateNeg,
    saveCorrectAnswers: Number(form.saveCorrectAnswers || 0),
    reviewAnswers: form.reviewAnswers,
    expiredTime: form.enableTimeControl ? Number(form.expiredTime || 0) : 0,
    displayChartDegreeCertainty: Number(form.displayChartDegreeCertainty || 0),
    sendEmailChartDegreeCertainty: Number(form.sendEmailChartDegreeCertainty || 0),
    notDisplayBalancePercentageCategorieQuestion: Number(form.notDisplayBalancePercentageCategorieQuestion || 0),
    displayChartDegreeCertaintyCategory: Number(form.displayChartDegreeCertaintyCategory || 0),
    gatherQuestionsCategories: Number(form.gatherQuestionsCategories || 0),
    pageResultConfiguration: buildPageResultConfiguration(form.pageResultConfiguration),
    textWhenFinished: form.textWhenFinished,
    textWhenFinishedFailure: form.textWhenFinishedFailure,
  }
}

async function loadConfiguration() {
  isLoading.value = true

  try {
    const response = await exerciseService.getExerciseConfiguration(
      getContextParams(),
      isEditMode.value ? exerciseId.value : null,
    )
    fillForm(response)
  } catch (error) {
    console.error("Error loading exercise configuration", error)
    showErrorNotification(t("Could not load exercise configuration"))
  } finally {
    isLoading.value = false
  }
}

async function saveConfiguration() {
  if (!(await formValidation.value.$validate())) {
    // The JSON field is in the advanced settings: open them so that its error shows.
    if (formValidation.value.finalExamAccessRule.json.$error) {
      showAdvancedSettings.value = true
    }

    return
  }

  isSaving.value = true

  try {
    const response = await exerciseService.saveExerciseConfiguration(
      buildPayload(),
      getContextParams(),
      isEditMode.value ? exerciseId.value : null,
    )

    showSuccessNotification(t("Exercise settings saved."))
    fillForm(response)
    formValidation.value.$reset()

    if (response.exerciseId) {
      await router.push({
        name: "ExerciseQuestions",
        params: { ...route.params, exerciseId: response.exerciseId },
        query: getContextParams(),
      })
    }
  } catch (error) {
    console.error("Error saving exercise configuration", error)
    showErrorNotification(
      error?.response?.data?.detail ||
        error?.response?.data?.["hydra:description"] ||
        error?.response?.data?.error ||
        t("Could not save exercise"),
    )
  } finally {
    isSaving.value = false
  }
}

watch(
  () => form.feedbackType,
  (feedbackType) => {
    if ([1, 3, 4].includes(Number(feedbackType))) {
      form.resultsDisabled = 0
      form.type = 2
    }
  },
)

watch(
  () => form.questionSelectionType,
  (selectionType) => {
    if (2 !== Number(selectionType)) {
      form.random = 0
      form.randomByCategory = 0
    }
  },
)

watch(
  () => form.random,
  (randomCount) => {
    if (0 === Number(randomCount)) {
      form.randomByCategory = 0
    }
  },
)

onMounted(loadConfiguration)
</script>
