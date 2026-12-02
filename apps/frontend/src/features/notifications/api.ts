import { api } from '@/lib/axios'
import type {
  NotificationChannel,
  NotificationChannelPayload,
  NotificationTestResult,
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
