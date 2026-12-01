import { isAxiosError } from 'axios'
import { toast } from 'vue-sonner'

/**
 * Laravel's stock messages say nothing useful to an operator, so they are
 * replaced with a status-specific explanation instead of being shown as-is.
 */
const GENERIC_SERVER_MESSAGES = new Set([
  'server error',
  'this action is unauthorized.',
  'unauthenticated.',
  'not found',
  'not found.',
  'too many attempts.',
  'csrf token mismatch.',
  'service unavailable',
])

const STATUS_MESSAGES: Record<number, string> = {
  401: 'Your session has ended. Sign in again to continue.',
  403: "You don't have permission to do this. Ask an owner or admin if you need access.",
  404: 'It may have been deleted, or you no longer have access to it.',
  409: 'Something else is already in progress. Wait for it to finish and try again.',
  419: 'Your session expired. Refresh the page and try again.',
  429: 'Too many requests. Wait a moment and try again.',
  500: 'The server hit an unexpected error. Try again, and check the API logs if it keeps happening.',
  502: 'The API is not responding. It may be restarting — try again in a moment.',
  503: 'The service is temporarily unavailable. Try again in a moment.',
  504: 'The API took too long to respond. Try again in a moment.',
}

const NETWORK_MESSAGE = "Can't reach the HelixDeploy API. Check your connection and try again."

function firstValidationMessage(errors: unknown): string | null {
  if (errors === null || typeof errors !== 'object') {
    return null
  }

  for (const messages of Object.values(errors as Record<string, unknown>)) {
    if (Array.isArray(messages) && typeof messages[0] === 'string' && messages[0] !== '') {
      return messages[0]
    }
  }

  return null
}

/**
 * Explains why a request failed, in words an operator can act on.
 * Returns null when there is nothing more specific to say than the caller's own message.
 */
export function apiErrorReason(error: unknown): string | null {
  if (!isAxiosError(error)) {
    return null
  }

  if (error.code === 'ERR_CANCELED') {
    return null
  }

  const response = error.response

  if (response === undefined) {
    return NETWORK_MESSAGE
  }

  const data = response.data as { message?: unknown; errors?: unknown; error?: unknown } | undefined
  const status = response.status

  if (status === 422) {
    const fieldMessage = firstValidationMessage(data?.errors)

    if (fieldMessage !== null) {
      return fieldMessage
    }
  }

  const message = typeof data?.message === 'string' ? data.message.trim() : ''

  if (message !== '' && !GENERIC_SERVER_MESSAGES.has(message.toLowerCase())) {
    return message
  }

  if (STATUS_MESSAGES[status] !== undefined) {
    return STATUS_MESSAGES[status]
  }

  return status >= 500 ? STATUS_MESSAGES[500] : null
}

/**
 * The reason a request failed, or `fallback` when there is no better explanation.
 */
export function extractApiErrorMessage(error: unknown, fallback: string): string {
  return apiErrorReason(error) ?? fallback
}

/**
 * "Unable to load site." plus the reason, for inline error panels.
 */
export function describeApiError(error: unknown, summary: string): string {
  const reason = apiErrorReason(error)

  return reason === null || reason === summary ? summary : `${summary} ${reason}`
}

/**
 * Shows an error toast whose title says what failed and whose description says why.
 */
export function toastApiError(title: string, error: unknown): void {
  const reason = apiErrorReason(error)

  if (reason === null || reason === title) {
    toast.error(title)
    return
  }

  // Long enough to read a sentence of explanation; the close button dismisses it sooner.
  toast.error(title, { description: reason, duration: 8000 })
}
