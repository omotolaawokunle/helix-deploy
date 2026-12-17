import { api } from '@/lib/axios'
import type {
  NotificationChannel,
  NotificationChannelPayload,
  NotificationTestResult,
  UserNotification,
  UserNotificationPage,
} from '@/features/notifications/types'

interface ResourceResponse<T> {
  data: T
}

export async function fetchNotificationChannels(organizationId: string): Promise<NotificationChannel[]> {
  const response = await api.get<ResourceResponse<NotificationChannel[]>>(
    `/api/v1/organizations/${organizationId}/notification-channels`,
    { params: { per_page: 100 } },
  )

  return response.data.data
}

export async function createNotificationChannel(
  organizationId: string,
  payload: NotificationChannelPayload,
): Promise<NotificationChannel> {
  const response = await api.post<ResourceResponse<NotificationChannel>>(
    `/api/v1/organizations/${organizationId}/notification-channels`,
    payload,
  )

  return response.data.data
}

export async function updateNotificationChannel(
  channelId: string,
  payload: NotificationChannelPayload,
): Promise<NotificationChannel> {
  const response = await api.put<ResourceResponse<NotificationChannel>>(
    `/api/v1/notification-channels/${channelId}`,
    payload,
  )

  return response.data.data
}

export async function deleteNotificationChannel(channelId: string): Promise<void> {
  await api.delete(`/api/v1/notification-channels/${channelId}`)
}

export async function testNotificationChannel(channelId: string): Promise<NotificationTestResult> {
  const response = await api.post<ResourceResponse<NotificationTestResult>>(
    `/api/v1/notification-channels/${channelId}/test`,
  )

  return response.data.data
}

interface UserNotificationListResponse {
  data: UserNotification[]
  meta: { current_page: number, last_page: number, unreadCount: number }
}

export async function fetchUserNotifications(
  organizationId: string,
  options: { unread?: boolean, page?: number, perPage?: number } = {},
): Promise<UserNotificationPage> {
  const response = await api.get<UserNotificationListResponse>(
    `/api/v1/organizations/${organizationId}/notifications`,
    {
      params: {
        page: options.page ?? 1,
        per_page: options.perPage ?? 20,
        ...(options.unread === true ? { unread: 1 } : {}),
      },
    },
  )

  return {
    notifications: response.data.data,
    unreadCount: response.data.meta.unreadCount,
    hasMore: response.data.meta.current_page < response.data.meta.last_page,
  }
}

export async function markUserNotificationRead(notificationId: string): Promise<void> {
  await api.post(`/api/v1/notifications/${notificationId}/read`)
}

export async function markAllUserNotificationsRead(organizationId: string): Promise<void> {
  await api.post(`/api/v1/organizations/${organizationId}/notifications/read-all`)
}
