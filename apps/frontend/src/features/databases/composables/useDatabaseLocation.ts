import { computed, type ComputedRef } from 'vue'
import { useRoute, useRouter, type RouteLocationRaw } from 'vue-router'
import type { DatabaseEngine } from '@/features/databases/types'

export type DatabaseView = 'browse' | 'users' | 'backups'

export interface DatabaseLocation {
  engine: DatabaseEngine | null
  database: string | null
  /** Null for the default schema, and without a table. */
  schema: string | null
  table: string | null
  view: DatabaseView
}

const PARAMS = { engine: 'engine', database: 'database', schema: 'schema', table: 'table', view: 'view' } as const

/**
 * Keeps what is open in the URL, so a reload, a shared link and the back button work.
 * Filters stay out of it: their values can be personal data, and URLs end up in logs.
 */
export function useDatabaseLocation(): {
  location: ComputedRef<DatabaseLocation>
  linkTo: (next: Partial<DatabaseLocation>) => RouteLocationRaw
  go: (next: Partial<DatabaseLocation>) => void
} {
  const route = useRoute()
  const router = useRouter()

  function read(name: string): string | null {
    const value = route.query[name]

    return typeof value === 'string' && value !== '' ? value : null
  }

  const location = computed((): DatabaseLocation => {
    const engine = read(PARAMS.engine)
    const view = read(PARAMS.view)

    return {
      engine: engine === 'postgresql' || engine === 'mysql' ? engine : null,
      database: read(PARAMS.database),
      schema: read(PARAMS.schema),
      table: read(PARAMS.table),
      view: view === 'users' || view === 'backups' ? view : 'browse',
    }
  })

  /** Opening something closes what was inside the old choice, unless `next` names it. */
  function linkTo(next: Partial<DatabaseLocation>): RouteLocationRaw {
    const current = location.value
    const engine = next.engine !== undefined ? next.engine : current.engine
    const database = next.database !== undefined ? next.database : next.engine !== undefined ? null : current.database
    const view = next.view ?? 'browse'
    const query = { ...route.query }

    for (const [name, value] of Object.entries({
      [PARAMS.engine]: engine,
      [PARAMS.database]: database,
      [PARAMS.schema]: next.schema ?? null,
      [PARAMS.table]: next.table ?? null,
      [PARAMS.view]: view === 'browse' ? null : view,
    })) {
      if (value === null) {
        delete query[name]
      } else {
        query[name] = value
      }
    }

    return { query }
  }

  return { location, linkTo, go: next => void router.push(linkTo(next)) }
}
