<script setup lang="ts">
import { computed, ref, toRef, watch } from 'vue'
import { RouterLink, type RouteLocationRaw } from 'vue-router'
import { toast } from 'vue-sonner'
import { ArchiveIcon, DatabaseIcon, EllipsisIcon, KeyRoundIcon, Trash2Icon, UserPlusIcon } from '@lucide/vue'
import ConfirmDestructiveDialog from '@/components/common/ConfirmDestructiveDialog.vue'
import LoadErrorPanel from '@/components/common/LoadErrorPanel.vue'
import { Button } from '@/components/ui/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { useServerDatabasesChannel } from '@/composables/useServerDatabasesChannel'
import CreateDatabaseSheet from '@/features/databases/components/CreateDatabaseSheet.vue'
import DatabaseBackupsPanel from '@/features/databases/components/DatabaseBackupsPanel.vue'
import DatabaseListPane from '@/features/databases/components/DatabaseListPane.vue'
import DatabaseNavLink from '@/features/databases/components/DatabaseNavLink.vue'
import DatabaseRowsPane from '@/features/databases/components/DatabaseRowsPane.vue'
import DatabaseTableNav from '@/features/databases/components/DatabaseTableNav.vue'
import DatabaseTablesPane from '@/features/databases/components/DatabaseTablesPane.vue'
import DatabaseTaskStatusBadge from '@/features/databases/components/DatabaseTaskStatusBadge.vue'
import DatabaseUsersPanel from '@/features/databases/components/DatabaseUsersPanel.vue'
import DatabaseWorkspace from '@/features/databases/components/DatabaseWorkspace.vue'
import { useBrowseResult } from '@/features/databases/composables/useBrowseResult'
import { useDatabaseLocation } from '@/features/databases/composables/useDatabaseLocation'
import { useServerDatabaseTasks } from '@/features/databases/composables/useServerDatabaseTasks'
import { dropDatabase, MAX_LISTED_BACKUPS } from '@/features/databases/managementApi'
import { DATABASE_ENGINE_LABELS, describeOperation, isActiveTask } from '@/features/databases/managementTypes'
import {
  schemaOf,
  tableLabel,
  type DatabaseBrowseResponse,
  type DatabaseEngine,
  type DatabaseRowQueryParams,
  type DatabaseTableDetail,
  type DatabaseTableRead,
} from '@/features/databases/types'
import {
  fetchServerDatabases,
  fetchServerDatabaseTables,
  fetchServerServices,
  readServerDatabaseTable,
} from '@/features/servers/api'
import { describeApiError, toastApiError } from '@/lib/api-error'
import { formatRelativeTime } from '@/lib/format'

/** The picker needs a value for "no database chosen", and no database can be named this. */
const ALL_DATABASES = '*'
const RECENT_MS = 7 * 24 * 60 * 60 * 1000

interface Props {
  serverId: string
  isProduction?: boolean
  canManage?: boolean
}

const props = withDefaults(defineProps<Props>(), {
  isProduction: false,
  canManage: false,
})

const serverId = toRef(props, 'serverId')
const { location, linkTo, go } = useDatabaseLocation()

const engines = ref<DatabaseEngine[] | null>(null)
const enginesError = ref<string | null>(null)
const engine = computed((): DatabaseEngine | null => {
  const wanted = location.value.engine

  return wanted !== null && engines.value?.includes(wanted) ? wanted : engines.value?.[0] ?? null
})
const database = computed(() => location.value.database)
const table = computed(() => (database.value === null ? null : location.value.table))
const schema = computed(() => location.value.schema)
const view = computed(() => location.value.view)

async function loadEngines(): Promise<void> {
  enginesError.value = null

  try {
    const services = await fetchServerServices(serverId.value)
    engines.value = (['postgresql', 'mysql'] as const)
      .filter(key => services.some(service => service.key === key && service.installed))
  } catch (error) {
    enginesError.value = describeApiError(error, 'Unable to check which databases this server runs.')
  }
}

watch(serverId, () => {
  engines.value = null
  void loadEngines()
}, { immediate: true })

const databaseList = useBrowseResult({
  key: () => (engine.value === null ? null : `${serverId.value}:${engine.value}`),
  fetch: refresh => fetchServerDatabases(serverId.value, { engine: engine.value!, refresh }),
  errorSummary: 'Unable to list the databases.',
})
const tableList = useBrowseResult({
  key: () => (engine.value === null || database.value === null ? null : `${serverId.value}:${engine.value}:${database.value}`),
  fetch: refresh => fetchServerDatabaseTables(serverId.value, database.value!, { engine: engine.value!, refresh }),
  errorSummary: 'Unable to list the tables.',
})
const readySignal = ref(0)

const databases = computed(() => databaseList.data.value?.databases ?? [])
const tables = computed(() => tableList.data.value?.tableDetails ?? [])
// A link can open a database before the list has loaded.
const pickable = computed(() => (database.value === null || databases.value.includes(database.value)
  ? databases.value
  : [database.value, ...databases.value]))
const currentLabel = computed(() => [
  database.value ?? 'All databases',
  table.value !== null ? tableLabel(table.value, schema.value) : (view.value === 'users' ? 'Users' : view.value === 'backups' ? 'Backups' : null),
].filter(part => part !== null).join(' / '))

const openTable = computed(() => tables.value.find(entry => entry.name === table.value && schemaOf(entry) === schema.value))

function linkToTable(entry: DatabaseTableDetail): RouteLocationRaw {
  return linkTo({ schema: schemaOf(entry), table: entry.name })
}

function readTable(read: DatabaseTableRead, query: DatabaseRowQueryParams, refresh: boolean): Promise<DatabaseBrowseResponse> {
  return readServerDatabaseTable(serverId.value, database.value!, table.value!, read, {
    engine: engine.value!,
    refresh,
    schema: schema.value,
    ...query,
  })
}

useServerDatabasesChannel(serverId, {
  onServerDatabaseReady: () => {
    databaseList.poke()
    tableList.poke()
    readySignal.value += 1
  },
  onServerDatabasesChanged: () => void reloadTasks(),
})

const createKind = ref<'database' | 'user'>('database')
const isCreateOpen = ref(false)
const dropping = ref<string | null>(null)
const usersRefreshKey = ref(0)

const { operations, backups, reload: reloadTasks } = useServerDatabaseTasks(serverId, () => {
  usersRefreshKey.value += 1

  if (engine.value !== null) {
    databaseList.refresh()
  }

  if (database.value !== null) {
    tableList.refresh()
  }
})

// Running work, anything that failed, and restores: those say where the old data is.
const recentOperations = computed(() => operations.value
  .filter(operation => isActiveTask(operation)
    || ((operation.status === 'failed' || operation.keptAs !== null) && Date.now() - Date.parse(operation.createdAt) < RECENT_MS))
  .slice(0, 3))

function openCreate(kind: 'database' | 'user'): void {
  createKind.value = kind
  isCreateOpen.value = true
}

async function confirmDrop(): Promise<void> {
  const name = dropping.value
  dropping.value = null

  if (name === null || engine.value === null) {
    return
  }

  try {
    await dropDatabase(serverId.value, engine.value, name)
    toast.success(`Dropping ${name}.`)
    go({ database: null })
    void reloadTasks()
  } catch (error) {
    toastApiError('Unable to drop the database.', error)
  }
}
</script>

<template>
  <div class="space-y-4">
    <LoadErrorPanel v-if="enginesError !== null" :message="enginesError" @retry="loadEngines" />

    <div v-else-if="engines === null" class="panel h-96 p-4" role="status">
      <span class="sr-only">Loading databases</span>
      <Skeleton class="h-5 w-40" />
    </div>

    <div v-else-if="engine === null" class="panel px-6 py-12" data-testid="no-database-engine">
      <h2 class="text-sm font-medium">
        This server has no database engine
      </h2>
      <p class="mt-1 max-w-prose text-sm text-muted-foreground">
        Install PostgreSQL or MySQL from the Overview tab to create databases, browse their data and back them up here.
      </p>
      <Button as-child size="sm" variant="outline" class="mt-4">
        <RouterLink :to="{ query: {} }">
          Open Overview
        </RouterLink>
      </Button>
    </div>

    <template v-else>
      <ul v-if="recentOperations.length > 0" class="panel divide-y" data-testid="database-operations">
        <li v-for="operation in recentOperations" :key="operation.id" class="px-4 py-3 text-sm">
          <p class="flex flex-wrap items-center gap-2">
            <DatabaseTaskStatusBadge :status="operation.status" />
            <span class="min-w-0 break-words font-medium">{{ describeOperation(operation) }}</span>
            <span class="text-muted-foreground">{{ formatRelativeTime(operation.createdAt) }}</span>
          </p>
          <p v-if="operation.error" class="mt-1 whitespace-pre-wrap break-words text-destructive">
            {{ operation.error }}
          </p>
          <p v-else-if="operation.keptAs && operation.status === 'succeeded'" class="mt-1 text-muted-foreground">
            The previous data is in <span class="break-all font-mono text-foreground">{{ operation.keptAs }}</span>. Drop it when you no longer need it.
          </p>
        </li>
      </ul>

      <!-- The page already carries the production banner; a second red banner here
           drowned it out. Keep the useful part as a note. -->
      <p v-if="isProduction" class="text-sm text-muted-foreground" data-testid="database-production-note">
        Browsing is read-only, but this is production data and may include personal or secret values.
      </p>

      <DatabaseWorkspace :current="currentLabel">
        <template #nav>
          <div class="space-y-2 border-b p-2">
            <Select
              v-if="engines.length > 1"
              :model-value="engine"
              @update:model-value="value => go({ engine: value as DatabaseEngine })"
            >
              <SelectTrigger class="w-full bg-background" aria-label="Database engine" data-testid="engine-picker">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem v-for="option in engines" :key="option" :value="option">
                  {{ DATABASE_ENGINE_LABELS[option] }}
                </SelectItem>
              </SelectContent>
            </Select>
            <Select
              :model-value="database ?? ALL_DATABASES"
              @update:model-value="value => go({ database: value === ALL_DATABASES ? null : String(value), view })"
            >
              <SelectTrigger class="w-full min-w-0 bg-background" aria-label="Database" data-testid="database-picker">
                <SelectValue class="min-w-0 truncate" />
              </SelectTrigger>
              <SelectContent class="max-h-80">
                <SelectItem :value="ALL_DATABASES">
                  All databases
                </SelectItem>
                <SelectItem v-for="name in pickable" :key="name" :value="name" class="font-mono text-xs">
                  {{ name }}
                </SelectItem>
              </SelectContent>
            </Select>
          </div>
          <nav class="space-y-0.5 border-b p-2" aria-label="Database">
            <DatabaseNavLink :to="linkTo({})" :icon="DatabaseIcon" :label="database === null ? 'Databases' : 'Overview'" :is-current="view === 'browse' && table === null" />
            <DatabaseNavLink :to="linkTo({ view: 'users' })" :icon="KeyRoundIcon" label="Users" :is-current="view === 'users'" />
            <DatabaseNavLink :to="linkTo({ view: 'backups' })" :icon="ArchiveIcon" label="Backups" :is-current="view === 'backups'" />
          </nav>
          <DatabaseTableNav
            v-if="database !== null"
            :key="database"
            :tables="tables"
            :is-loading="tableList.isBusy.value && tableList.data.value === null"
            :selected="openTable"
            :link-to="linkToTable"
          />
        </template>

        <DatabaseUsersPanel
          v-if="view === 'users'"
          :server-id="serverId"
          :engine="engine"
          :database="database"
          :can-manage="canManage"
          :refresh-key="usersRefreshKey"
          @add="openCreate('user')"
          @queued="reloadTasks"
        />
        <DatabaseBackupsPanel
          v-else-if="view === 'backups'"
          :server-id="serverId"
          :engine="engine"
          :database="database"
          :can-manage="canManage"
          :is-production="isProduction"
          :databases="databases"
          :backups="backups"
          @changed="reloadTasks"
        />
        <DatabaseListPane
          v-else-if="database === null"
          :engine="engine"
          :databases="databases"
          :backups="backups"
          :has-all-backups="backups.length < MAX_LISTED_BACKUPS"
          :is-loaded="databaseList.data.value !== null"
          :is-busy="databaseList.isBusy.value"
          :is-slow="databaseList.isSlow.value"
          :error="databaseList.error.value"
          :can-manage="canManage"
          :link-to="name => linkTo({ database: name })"
          @refresh="databaseList.refresh"
          @create="openCreate('database')"
        />
        <DatabaseRowsPane
          v-else-if="table !== null"
          :key="JSON.stringify([engine, database, schema, table])"
          :table="table"
          :schema="schema"
          :row-estimate="openTable?.rowEstimate ?? null"
          :read-table="readTable"
          :ready-signal="readySignal"
        />
        <DatabaseTablesPane
          v-else
          :key="database"
          :database="database"
          :engine="engine"
          :tables="tables"
          :is-loaded="tableList.data.value !== null"
          :is-busy="tableList.isBusy.value"
          :is-slow="tableList.isSlow.value"
          :error="tableList.error.value"
          :link-to="linkToTable"
          @refresh="tableList.refresh"
        >
          <template v-if="canManage" #actions>
            <DropdownMenu>
              <DropdownMenuTrigger as-child>
                <Button type="button" size="icon-sm" variant="ghost" :aria-label="`More actions for ${database}`" data-testid="database-actions">
                  <EllipsisIcon aria-hidden="true" />
                </Button>
              </DropdownMenuTrigger>
              <DropdownMenuContent align="end" class="w-48">
                <DropdownMenuItem @select="openCreate('user')">
                  <UserPlusIcon aria-hidden="true" />
                  Add user
                </DropdownMenuItem>
                <DropdownMenuItem @select="go({ view: 'backups' })">
                  <ArchiveIcon aria-hidden="true" />
                  Back up or restore
                </DropdownMenuItem>
                <DropdownMenuItem variant="destructive" data-testid="drop-database" @select="dropping = database">
                  <Trash2Icon aria-hidden="true" />
                  Drop database
                </DropdownMenuItem>
              </DropdownMenuContent>
            </DropdownMenu>
          </template>
        </DatabaseTablesPane>
      </DatabaseWorkspace>

      <CreateDatabaseSheet
        v-model:open="isCreateOpen"
        :server-id="serverId"
        :engine="engine"
        :kind="createKind"
        :databases="databases"
        :database="database"
        @queued="reloadTasks"
      />
      <ConfirmDestructiveDialog
        v-if="dropping !== null"
        :open="true"
        title="Drop database"
        :description="`All data in ${dropping} is deleted from the server. Only a backup can bring it back.`"
        :confirm-text="dropping"
        confirm-button-label="Drop database"
        @update:open="(value) => { if (!value) dropping = null }"
        @confirm="confirmDrop"
      />
    </template>
  </div>
</template>
