import { api } from '@/lib/axios'
import type { DatabaseEngine } from '@/features/databases/types'
import type {
  BackupDestination,
  BackupSchedule,
  BackupSchedulePayload,
  CreateBackupDestinationPayload,
  DatabaseBackup,
  DatabaseOperation,
  DatabaseUserRecord,
  RestorePayload,
} from '@/features/databases/managementTypes'

interface ResourceResponse<T> {
  data: T
}

async function list<T>(url: string, perPage: number): Promise<T[]> {
  const response = await api.get<ResourceResponse<T[]>>(`/api/v1${url}`, { params: { per_page: perPage } })

  return response.data.data
}

async function send<T>(method: 'post' | 'put', url: string, payload?: object): Promise<T> {
  const response = await api[method]<ResourceResponse<T>>(`/api/v1${url}`, payload)

  return response.data.data
}

export const fetchDatabaseOperations = (serverId: string): Promise<DatabaseOperation[]> =>
  list(`/servers/${serverId}/database-operations`, 10)

export const fetchDatabaseUsers = (serverId: string): Promise<DatabaseUserRecord[]> =>
  list(`/servers/${serverId}/database-users`, 100)

export const MAX_LISTED_BACKUPS = 100

export const fetchServerBackups = (serverId: string): Promise<DatabaseBackup[]> =>
  list(`/servers/${serverId}/database-backups`, MAX_LISTED_BACKUPS)

export const fetchOrganizationBackups = (organizationId: string): Promise<DatabaseBackup[]> =>
  list(`/organizations/${organizationId}/database-backups`, 100)

export const fetchBackupSchedules = (serverId: string): Promise<BackupSchedule[]> =>
  list(`/servers/${serverId}/backup-schedules`, 100)

export const fetchBackupDestinations = (organizationId: string): Promise<BackupDestination[]> =>
  list(`/organizations/${organizationId}/backup-destinations`, 100)

export const createDatabase = (
  serverId: string,
  payload: { engine: DatabaseEngine; name: string; username?: string },
): Promise<DatabaseOperation> => send('post', `/servers/${serverId}/databases`, payload)

export async function dropDatabase(serverId: string, engine: DatabaseEngine, database: string): Promise<void> {
  await api.delete(`/api/v1/servers/${serverId}/databases/${encodeURIComponent(database)}`, { data: { engine } })
}

export const createDatabaseUser = (
  serverId: string,
  payload: { engine: DatabaseEngine; username: string; database: string },
): Promise<DatabaseOperation> => send('post', `/servers/${serverId}/database-users`, payload)

export async function removeDatabaseUser(userId: string): Promise<void> {
  await api.delete(`/api/v1/database-users/${userId}`)
}

export async function revealDatabasePassword(userId: string): Promise<string> {
  const result = await send<{ value: string }>('post', `/database-users/${userId}/reveal`)

  return result.value
}

export const startBackup = (
  serverId: string,
  payload: { engine: DatabaseEngine; database: string; destinationId: string },
): Promise<DatabaseBackup> => send('post', `/servers/${serverId}/database-backups`, payload)

export async function deleteBackup(backupId: string): Promise<void> {
  await api.delete(`/api/v1/database-backups/${backupId}`)
}

export const restoreBackup = (serverId: string, payload: RestorePayload): Promise<DatabaseOperation> =>
  send('post', `/servers/${serverId}/database-restores`, payload)

export const createBackupSchedule = (serverId: string, payload: BackupSchedulePayload): Promise<BackupSchedule> =>
  send('post', `/servers/${serverId}/backup-schedules`, payload)

export const updateBackupSchedule = (scheduleId: string, payload: BackupSchedulePayload): Promise<BackupSchedule> =>
  send('put', `/backup-schedules/${scheduleId}`, payload)

export async function deleteBackupSchedule(scheduleId: string): Promise<void> {
  await api.delete(`/api/v1/backup-schedules/${scheduleId}`)
}

export const createBackupDestination = (
  organizationId: string,
  payload: CreateBackupDestinationPayload,
): Promise<BackupDestination> => send('post', `/organizations/${organizationId}/backup-destinations`, payload)

export async function deleteBackupDestination(destinationId: string): Promise<void> {
  await api.delete(`/api/v1/backup-destinations/${destinationId}`)
}
