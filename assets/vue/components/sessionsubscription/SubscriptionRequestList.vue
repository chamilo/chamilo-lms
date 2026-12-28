<template>
  <BaseMessage
    v-if="error"
    severity="error"
    class="mb-4"
  >
    {{ error }}
  </BaseMessage>

  <BaseTable
    v-model:rows="pageSize"
    :is-loading="isLoading"
    :lazy="true"
    :text-for-empty="t('No data available')"
    :total-items="total"
    :values="items"
    data-key="id"
    @page="onPage"
  >
    <Column
      v-if="'mine' !== list"
      :header="t('Learner')"
    >
      <template #body="{ data }">{{ data.user.fullName }} ({{ data.user.username }})</template>
    </Column>
    <Column :header="t('Session')">
      <template #body="{ data }">
        <div class="font-semibold">
          <router-link
            v-if="'queue' === list"
            :to="{ name: 'AdminSessionOverview', query: { id_session: data.session.id } }"
            :title="t('View session details')"
            class="text-primary hover:underline"
          >
            {{ data.session.title }}
          </router-link>
          <!-- A student boss has no access to the administration overview: this is the public page. -->
          <a
            v-else-if="'approvals' === list"
            :href="`/sessions/${data.session.id}/about/`"
            :title="t('View session details')"
            class="text-primary hover:underline"
          >
            {{ data.session.title }}
          </a>
          <template v-else>{{ data.session.title }}</template>
        </div>
        <div class="text-caption text-gray-90">
          <span v-if="data.session.startDate">{{ abbreviatedDate(data.session.startDate) }}</span>
          <span v-if="null !== data.session.teachingHours">
            · {{ t("Teaching hours") }}: {{ data.session.teachingHours }}
          </span>
          <span v-if="null !== data.session.cost"> · {{ t("Cost") }}: {{ data.session.cost }}</span>
        </div>
      </template>
    </Column>
    <Column
      v-if="'mine' !== list"
      :header="t('Seats occupation')"
    >
      <template #body="{ data }">
        <router-link
          v-if="'queue' === list"
          :to="{ name: 'SessionSubscriptionQueue', query: { sid: data.session.id } }"
          :title="t('View queue for this session')"
          class="text-primary hover:underline"
        >
          {{ seatsOccupation(data.session) }}
        </router-link>
        <template v-else>{{ seatsOccupation(data.session) }}</template>
      </template>
    </Column>
    <Column :header="t('Requested on')">
      <template #body="{ data }">{{ numericDatetime(data.requestedAt) }}</template>
    </Column>
    <Column :header="t('Status')">
      <template #body="{ data }">
        <BaseTag
          :label="statusLabel(data.status)"
          :type="statusType(data.status)"
        />
        <div
          v-if="data.reason"
          class="text-caption text-gray-90"
        >
          {{ data.reason }}
        </div>
      </template>
    </Column>
    <Column :header="t('Actions')">
      <template #body="{ data }">
        <div class="flex gap-2">
          <template v-if="canDecide(data)">
            <BaseButton
              :label="t('Approve')"
              :name="`approve_${data.id}`"
              icon="confirm"
              only-icon
              size="small"
              type="success-text"
              :disabled="busy"
              @click="confirmApproval(data)"
            />
            <BaseButton
              :label="t('Reject')"
              :name="`reject_${data.id}`"
              icon="close"
              only-icon
              size="small"
              type="danger-text"
              :disabled="busy"
              @click="openRejection(data)"
            />
          </template>
          <BaseButton
            v-if="'mine' === list && isPending(data.status)"
            :label="t('Cancel request')"
            :name="`cancel_${data.id}`"
            icon="delete"
            only-icon
            size="small"
            type="danger-text"
            :disabled="busy"
            @click="confirmCancellation(data)"
          />
        </div>
      </template>
    </Column>
  </BaseTable>

  <BaseDialogConfirmCancel
    v-model:is-visible="rejectionVisible"
    :title="t('Reject')"
    :confirm-label="t('Reject')"
    confirm-type="danger"
    @confirm-clicked="reject"
    @cancel-clicked="rejectionVisible = false"
  >
    <BaseTextArea
      id="rejection_reason"
      v-model="reason"
      name="rejection_reason"
      :label="t('Reason')"
    />
  </BaseDialogConfirmCancel>
</template>

<script setup>
import { onMounted, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseDialogConfirmCancel from "../basecomponents/BaseDialogConfirmCancel.vue"
import BaseMessage from "../basecomponents/BaseMessage.vue"
import BaseTable from "../basecomponents/BaseTable.vue"
import BaseTag from "../basecomponents/BaseTag.vue"
import BaseTextArea from "../basecomponents/BaseTextArea.vue"
import sessionSubscriptionService, { STATUS } from "../../services/sessionSubscriptionService"
import { useConfirmation } from "../../composables/useConfirmation"
import { useFormatDate } from "../../composables/formatDate"
import { useNotification } from "../../composables/notification"
import { useSubscriptionRequestStatus } from "../../composables/useSubscriptionRequestStatus"

const props = defineProps({
  list: {
    type: String,
    required: true,
    validator: (value) => ["mine", "approvals", "queue"].includes(value),
  },
  filters: {
    type: Object,
    default: () => ({}),
  },
})

const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const { abbreviatedDate, numericDatetime } = useFormatDate()
const { showSuccessNotification } = useNotification()
const { statusLabel, statusType, isPending, requestError } = useSubscriptionRequestStatus()

const items = ref([])
const total = ref(0)
const page = ref(1)
const pageSize = ref(20)
const isLoading = ref(false)
const busy = ref(false)
const error = ref("")
const rejectionVisible = ref(false)
const rejected = ref(null)
const reason = ref("")

async function load() {
  isLoading.value = true
  try {
    const response = await sessionSubscriptionService.list(props.list, {
      ...props.filters,
      page: page.value,
      itemsPerPage: pageSize.value,
    })
    items.value = response.items
    total.value = response.total
  } catch (exception) {
    error.value = requestError(exception)
  } finally {
    isLoading.value = false
  }
}

function onPage(event) {
  page.value = event.page + 1
  pageSize.value = event.rows
  load()
}

// Without a seat limit, only the occupied seats can be shown.
const seatsOccupation = ({ seats, takenSeats }) => (null === seats ? `${takenSeats}` : `${takenSeats} / ${seats}`)

const canDecide = (request) =>
  ("approvals" === props.list && STATUS.PENDING_BOSS === request.status) ||
  ("queue" === props.list && STATUS.PENDING_ADMIN === request.status)

const decide = (id, approve, text) =>
  "approvals" === props.list
    ? sessionSubscriptionService.decideAsBoss(id, approve, text)
    : sessionSubscriptionService.decideAsAdmin(id, approve, text)

async function run(action) {
  busy.value = true
  error.value = ""
  try {
    await action()
    showSuccessNotification(t("Saved"))
  } catch (exception) {
    error.value = requestError(exception)
  } finally {
    busy.value = false
    await load()
  }
}

function confirmApproval(request) {
  requireConfirmation({
    message: t("Please confirm your choice"),
    accept: () => run(() => decide(request.id, true, "")),
  })
}

function confirmCancellation(request) {
  requireConfirmation({
    message: t("Please confirm your choice"),
    accept: () => run(() => sessionSubscriptionService.cancel(request.id)),
  })
}

function openRejection(request) {
  rejected.value = request
  reason.value = ""
  rejectionVisible.value = true
}

function reject() {
  rejectionVisible.value = false
  run(() => decide(rejected.value.id, false, reason.value))
}

watch(
  () => [props.list, props.filters],
  () => {
    page.value = 1
    error.value = ""
    load()
  },
  { deep: true },
)

onMounted(load)
</script>
