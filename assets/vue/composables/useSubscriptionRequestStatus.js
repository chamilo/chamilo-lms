import { useI18n } from "vue-i18n"
import { STATUS } from "../services/sessionSubscriptionService"

export function useSubscriptionRequestStatus() {
  const { t } = useI18n()

  const statuses = {
    [STATUS.PENDING_BOSS]: { label: "Waiting for superior", type: "warning" },
    [STATUS.PENDING_ADMIN]: { label: "Waiting for an administrator", type: "warning" },
    [STATUS.REJECTED_BOSS]: { label: "Rejected by the student boss", type: "danger" },
    [STATUS.REJECTED_ADMIN]: { label: "Rejected by an administrator", type: "danger" },
    [STATUS.APPROVED]: { label: "Approved", type: "success" },
    [STATUS.CANCELLED]: { label: "Cancelled", type: "neutral" },
  }

  const statusLabel = (status) => t(statuses[status]?.label ?? "Unknown")
  const statusType = (status) => statuses[status]?.type ?? "neutral"
  const isPending = (status) => status === STATUS.PENDING_BOSS || status === STATUS.PENDING_ADMIN
  const requestError = (error) => error?.response?.data?.errors?.join(" ") || t("An error occurred")

  return { statusLabel, statusType, isPending, requestError }
}
