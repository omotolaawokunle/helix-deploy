export const SERVER_DATABASE_BROADCAST_EVENTS = {
  serverReady: 'server.database.ready',
  siteReady: 'site.database.ready',
  serverChanged: 'server.databases.changed',
} as const

export function privateServerDatabasesChannel(serverId: string): string {
  return `server.${serverId}.databases`
}

export type DatabaseEngine = 'postgresql' | 'mysql'

export type DatabaseBrowseKind = 'databases' | 'tables' | 'rows' | 'count' | 'value'

export type DatabaseBrowseStatus = 'loading' | 'ready' | 'failed'

export type DatabaseRowFilterOperator =
  | 'eq'
  | 'neq'
  | 'contains'
  | 'starts_with'
  | 'ends_with'
  | 'gt'
  | 'gte'
  | 'lt'
  | 'lte'
  | 'is_null'
  | 'is_not_null'

export interface DatabaseRowFilter {
  column: string
  operator: DatabaseRowFilterOperator
  value: string | null
}

export interface DatabaseRowSort {
  column: string
  direction: 'asc' | 'desc'
}

/** What to read of a table: a page of rows, how many there are, or one value in full. */
export type DatabaseTableRead = 'rows' | 'count' | 'value'

export interface DatabaseRowQueryParams {
  /** Schema of the table, with PostgreSQL. */
  schema?: string | null
  /** Column of the value to read. */
  column?: string
  page?: number
  limit?: number
  filter?: DatabaseRowFilter[]
  sort?: DatabaseRowSort | null
}

export interface DatabaseTableDetail {
  name: string
  /** Null with MySQL, which has no schemas. */
  schema: string | null
  isView: boolean
  /** The database's own estimate. Null for views and tables it has not counted yet. */
  rowEstimate: number | null
  sizeBytes: number | null
}

export interface DatabaseColumnDetail {
  name: string
  type: string
  nullable: boolean
  primaryKey: boolean
}

/** Null is SQL NULL, which is not the same as an empty string. */
export type DatabaseCell = string | null

export interface DatabaseBrowseResponse {
  status: DatabaseBrowseStatus
  kind: DatabaseBrowseKind | null
  engine: DatabaseEngine | null
  database: string | null
  table: string | null
  databases: string[]
  tables: string[]
  tableDetails: DatabaseTableDetail[]
  columns: string[]
  columnDetails: DatabaseColumnDetail[]
  rows: DatabaseCell[][]
  rowCount: number
  hasMore: boolean
  page: number
  offset: number
  limit: number | null
  filters: DatabaseRowFilter[]
  sort: string | null
  direction: 'asc' | 'desc'
  schema: string | null
  column: string | null
  count: number | null
  value: DatabaseCell
  /** A value with more characters than this was cut. */
  valueLimit: number | null
  message?: string | null
}

export interface ServerDatabaseBrowseReadyPayload {
  serverId: string
  organizationId: string
  engine: DatabaseEngine
  kind: DatabaseBrowseKind
  database: string | null
  table: string | null
  limit: number
  page?: number | null
  filters?: DatabaseRowFilter[]
  status: 'ready' | 'failed'
  message?: string | null
}

export interface SiteDatabaseBrowseReadyPayload {
  serverId: string
  organizationId: string
  siteId: string
  kind: DatabaseBrowseKind
  table: string | null
  limit: number
  page?: number | null
  filters?: DatabaseRowFilter[]
  status: 'ready' | 'failed'
  message?: string | null
}

const DEFAULT_SCHEMA = 'public'

/** Null stands for the default schema, so most links and names stay short. */
export function schemaOf(table: DatabaseTableDetail): string | null {
  return table.schema === DEFAULT_SCHEMA ? null : table.schema
}

export function tableLabel(table: string, schema: string | null): string {
  return schema === null ? table : `${schema}.${table}`
}

export const MAX_DATABASE_ROW_FILTERS = 5

export const DATABASE_ROW_FILTER_OPERATORS: Array<{ value: DatabaseRowFilterOperator; label: string }> = [
  { value: 'eq', label: 'is' },
  { value: 'neq', label: 'is not' },
  { value: 'contains', label: 'contains' },
  { value: 'starts_with', label: 'starts with' },
  { value: 'ends_with', label: 'ends with' },
  { value: 'gt', label: 'is more than' },
  { value: 'gte', label: 'is at least' },
  { value: 'lt', label: 'is less than' },
  { value: 'lte', label: 'is at most' },
  { value: 'is_null', label: 'is NULL' },
  { value: 'is_not_null', label: 'is not NULL' },
]

export function filterNeedsValue(operator: DatabaseRowFilterOperator): boolean {
  return operator !== 'is_null' && operator !== 'is_not_null'
}

export function filterOperatorLabel(operator: DatabaseRowFilterOperator): string {
  return DATABASE_ROW_FILTER_OPERATORS.find(option => option.value === operator)?.label ?? operator
}

const NUMERIC_TYPE = /^(big|small|tiny|medium)?int|^(integer|serial|bigserial|decimal|numeric|real|double|float|money)/i

export function isNumericType(type: string): boolean {
  return NUMERIC_TYPE.test(type)
}

const wholeNumber = new Intl.NumberFormat()
const shortNumber = new Intl.NumberFormat(undefined, { notation: 'compact', maximumFractionDigits: 1 })

export function formatCount(count: number): string {
  return wholeNumber.format(count)
}

export function formatShortCount(count: number): string {
  return shortNumber.format(count)
}
