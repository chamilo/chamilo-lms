import { ref } from "vue"
import { useNotification } from "./notification"
import documentsService from "../services/documents"
import SubmissionError from "../error/SubmissionError"

export function useDocumentCreate() {
  const { showErrorNotification } = useNotification()

  const isLoading = ref(false)
  const error = ref("")
  const created = ref(null)
  const violations = ref(null)

  /**
   * Creates a document. It rejects when the request fails.
   * @param {Object} payload
   * @returns {Promise<void>}
   */
  async function createWithFormData(payload) {
    error.value = ""
    violations.value = null
    isLoading.value = true

    try {
      const response = await documentsService.createWithFormData(payload)

      created.value = await response.json()
    } catch (e) {
      error.value = e.message
      violations.value = e instanceof SubmissionError ? e.errors : null
      showErrorNotification(e)

      throw e
    } finally {
      isLoading.value = false
    }
  }

  function onSendFormData(formRef) {
    if (!formRef) {
      return null
    }

    formRef.v$.$touch()

    if (!formRef.v$.$invalid) {
      // Prefer the live form item (includes TinyMCE contentFile and other
      // unvalidated fields) over v$.item.$model, which only mirrors keys
      // declared in validations().
      return createWithFormData(formRef.item ?? formRef.v$.item.$model)
    }

    return null
  }

  function resetForm(formRef, itemRef) {
    if (formRef) formRef.v$.$reset()
    if (itemRef) itemRef.value = {}
  }

  return {
    isLoading,
    error,
    created,
    violations,
    createWithFormData,
    onSendFormData,
    resetForm,
  }
}
