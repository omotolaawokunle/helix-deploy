import { onUnmounted, watch, type Ref } from 'vue'
import { getEcho } from '@/lib/echo'
import type { UserNotification } from '@/features/notifications/types'

const CREATED_EVENT = '.notification.created'

function isUserNotification(payload: unknown): payload is UserNotification {
  if (typeof payload !== 'object' || payload === null) {
    return false
  }

  const candidate = payload as Partial<UserNotification>

  return typeof candidate.id === 'string'
    && typeof candidate.organizationId === 'string'
    && typeof candidate.title === 'string'
}

/** Calls onCreated for each notification pushed to this person while the app is open. */
export function useUserNotificationChannel(
  userId: Ref<string | null>,
  onCreated: (notification: UserNotification) => void,
): void {
  let channelName: string | null = null

  function leave(): void {
    const echo = getEcho()

    if (echo !== undefined && channelName !== null) {
      echo.private(channelName).stopListening(CREATED_EVENT)
      echo.leave(channelName)
    }

    channelName = null
  }

  watch(
    userId,
    (id) => {
      leave()
      const echo = getEcho()

      // Without realtime the list still loads when the bell opens.
      if (id === null || echo === undefined) {
        return
      }

      channelName = `App.Models.User.${id}`
      echo.private(channelName).listen(CREATED_EVENT, (payload: unknown) => {
        if (isUserNotification(payload)) {
          onCreated(payload)
        }
      })
    },
    { immediate: true },
  )

  onUnmounted(leave)
}
