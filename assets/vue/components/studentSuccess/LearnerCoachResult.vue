<template>
  <article class="flex flex-col gap-4 rounded-lg border border-gray-25 p-4">
    <p class="text-sm text-gray-50">{{ new Date(item.completedAt).toLocaleString() }}</p>
    <p>{{ item.analysis.summary }}</p>
    <section v-if="item.analysis.strengths.length">
      <h3 class="mb-2 font-semibold">{{ t("What you're doing well") }}</h3>
      <ul class="list-disc space-y-1 ps-5">
        <li v-for="(strength, index) in item.analysis.strengths" :key="index">{{ strength }}</li>
      </ul>
    </section>
    <section v-if="item.analysis.topicsToReinforce.length">
      <h3 class="mb-2 font-semibold">{{ t("Topics to reinforce") }}</h3>
      <ul class="space-y-2">
        <li v-for="(topic, index) in item.analysis.topicsToReinforce" :key="index" class="rounded border border-gray-25 p-3">
          <strong>{{ topic.topic }}</strong>
          <span class="ms-2 text-sm">{{ t(priorities[topic.priority] || "Priority") }}</span>
          <p>{{ topic.why }}</p>
        </li>
      </ul>
    </section>
    <section v-if="item.analysis.nextSteps.length">
      <h3 class="mb-2 font-semibold">{{ t("Your next steps") }}</h3>
      <ol class="list-decimal space-y-1 ps-5">
        <li v-for="(step, index) in item.analysis.nextSteps" :key="index">{{ step.action }}</li>
      </ol>
    </section>
    <section v-if="item.analysis.studyTips.length">
      <h3 class="mb-2 font-semibold">{{ t("Study tips") }}</h3>
      <ul class="list-disc space-y-1 ps-5">
        <li v-for="(tip, index) in item.analysis.studyTips" :key="index">{{ tip.tip }}</li>
      </ul>
    </section>
    <p v-if="item.analysis.encouragement">{{ item.analysis.encouragement }}</p>
    <p class="text-sm text-gray-50">{{ t("Generated with AI. It may contain mistakes. If something seems wrong, talk to your teacher.") }}</p>
  </article>
</template>

<script setup>
import { useI18n } from "vue-i18n"

defineProps({ item: { type: Object, required: true } })
const { t } = useI18n()
const priorities = { high: "High priority", medium: "Medium priority", low: "Low priority" }
</script>
