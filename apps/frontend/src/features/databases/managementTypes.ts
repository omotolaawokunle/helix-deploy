import type { DatabaseEngine } from '@/features/databases/types'

export type DatabaseTaskStatus = 'pending' | 'running' | 'succeeded' | 'failed'

export type DatabaseOperationType =
  | 'create_database'
  | 'drop_database'
  | 'create_user'
  | 'drop_user'
  | 'restore_new'
  | 'restore_over'

export interface DatabaseOperation {
  id: string
  engine: DatabaseEngine
  type: DatabaseOperationType
  database: string | null
  username: string | null
  /** Where a restore put the data it replaced. */
  keptAs: string | null
  status: DatabaseTaskStatus
  error: string | null
  triggeredByName?: string | null
  finishedAt: string | null
  createdAt: string
}

export interface DatabaseUserRecord {
  id: string
  engine: DatabaseEngine
  username: string
  database: string
  createdAt: string
}

export interface DatabaseBackup {
  id: string
  /** Null once the server has been removed. */
  serverId: string | null
  serverName: string
  engine: DatabaseEngine
  database: string
  destinationName?: string | null
  scheduled: boolean
  status: DatabaseTaskStatus
  sizeBytes: number | null
  error: string | null
  finishedAt: string | null
  createdAt: string
}

export interface BackupSchedule {
  id: string
  engine: DatabaseEngine
  database: string
  destinationId: string
  destinationName?: string | null
  cronExpression: string
  keepLast: number
  enabled: boolean
  nextRunAt: string | null
  createdAt: string
}

export interface BackupSchedulePayload {
  engine: DatabaseEngine
  database: string
  destinationId: string
  cronExpression: string
  keepLast: number
  enabled: boolean
}

export interface BackupDestination {
  id: string
  name: string
  endpoint: string | null
  region: string
  bucket: string
  prefix: string
  createdAt: string
}

export interface CreateBackupDestinationPayload {
  name: string
  endpoint: string | null
  region: string
  bucket: string
  prefix: string | null
  accessKeyId: string
  secretAccessKey: string
}

export interface RestorePayload {
  backupId: string
  mode: 'new' | 'replace'
  database: string
  username?: string
}

export const DATABASE_ENGINE_LABELS: Record<DatabaseEngine, string> = {
  postgresql: 'PostgreSQL',
  mysql: 'MySQL',
}

export function isActiveTask(task: { status: DatabaseTaskStatus }): boolean {
  return task.status === 'pending' || task.status === 'running'
}

export function describeOperation(operation: DatabaseOperation): string {
  switch (operation.type) {
    case 'create_database':
      return `Create database ${operation.database}`
    case 'drop_database':
      return `Drop database ${operation.database}`
    case 'create_user':
      return `Create user ${operation.username}`
    case 'drop_user':
      return `Remove user ${operation.username}`
    case 'restore_new':
      return `Restore into new database ${operation.database}`
    case 'restore_over':
      return `Restore ${operation.database}`
  }
}

export function formatBytes(bytes: number | null): string {
  if (bytes === null) {
    return '—'
  }

  const units = ['B', 'KB', 'MB', 'GB', 'TB']
  const exponent = bytes === 0 ? 0 : Math.min(Math.floor(Math.log(bytes) / Math.log(1024)), units.length - 1)
  const value = bytes / 1024 ** exponent

  return `${exponent === 0 ? value : value.toFixed(1)} ${units[exponent]}`
}
