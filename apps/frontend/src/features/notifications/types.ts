/** App\Modules\Notifications\Enums\NotificationChannelType */
export type NotificationChannelType = 'email'

/** App\Modules\Notifications\Enums\NotificationEvent */
export type NotificationEvent =
  | 'deployment.succeeded'
  | 'deployment.failed'
  | 'deployment.rolled_back'
  | 'database.backup_failed'

export interface NotificationChannel {
  id: string
  organizationId: string
  name: string
  type: NotificationChannelType
  recipients: string[]
  events: NotificationEvent[]
  enabled: boolean
  createdAt: string | null
  updatedAt: string | null
}

export interface NotificationChannelPayload {
  name: string
  type: NotificationChannelType
  recipients: string[]
  events: NotificationEvent[]
  enabled: boolean
}

export interface NotificationTestResult {
  /** False when the API only logs mail, so nothing will arrive. */
  delivered: boolean
  message: string
}

export const NOTIFICATION_EVENTS: Array<{ value: NotificationEvent; label: string; description: string }> = [
  {
    value: 'deployment.failed',
    label: 'Deploy or rollback failed',
    description: 'Includes failed health checks.',
  },
  {
    value: 'deployment.rolled_back',
    label: 'Site rolled back',
    description: 'Manual and automatic rollbacks.',
  },
  {
    value: 'database.backup_failed',
    label: 'Database backup failed',
    description: 'Scheduled and manual backups.',
  },
  {
    value: 'deployment.succeeded',
    label: 'Deploy succeeded',
    description: 'One email for every successful deploy.',
  },
]

export function notificationEventLabel(event: NotificationEvent): string {
  return NOTIFICATION_EVENTS.find(option => option.value === event)?.label ?? event
}

/** A notification in the signed-in person's bell. Successful deploys never create one. */
export interface UserNotification {
  id: string
  organizationId: string
  event: Exclude<NotificationEvent, 'deployment.succeeded'>
  title: string
  summary: string | null
  /** App path the notification leads to, such as /deployments/…; null when it is gone. */
  path: string | null
  pathLabel: string | null
  readAt: string | null
  createdAt: string
}

export interface UserNotificationPage {
  notifications: UserNotification[]
  unreadCount: number
  hasMore: boolean
}
