import { useI18n } from "vue-i18n"
import { useNotification } from "./notification"

export const useUpload = () => {
  const { t } = useI18n()
  const notification = useNotification()

  const onCreated = (item) => {
    notification.showSuccessNotification(t("{0} created", [item.resourceNode.title]))
  }

  const onError = (message) => {
    notification.showErrorNotification(message)
  }

  return {
    onCreated,
    onError,
  }
}
