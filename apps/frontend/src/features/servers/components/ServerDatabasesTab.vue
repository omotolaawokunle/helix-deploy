<script setup lang="ts">
import { computed, onMounted, ref, toRef, watch } from 'vue'
import { toast } from 'vue-sonner'
import ConfirmDestructiveDialog from '@/components/common/ConfirmDestructiveDialog.vue'
import { Button } from '@/components/ui/button'
import { Label } from '@/components/ui/label'
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select'
import { useDatabaseBrowser } from '@/composables/useDatabaseBrowser'
import { useDatabaseRowQuery } from '@/composables/useDatabaseRowQuery'
import { useServerDatabasesChannel } from '@/composables/useServerDatabasesChannel'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import CreateDatabaseSheet from '@/features/databases/components/CreateDatabaseSheet.vue'
import DatabaseBackupsPanel from '@/features/databases/components/DatabaseBackupsPanel.vue'
import DatabaseTaskStatusBadge from '@/features/databases/components/DatabaseTaskStatusBadge.vue'
import DatabaseUsersPanel from '@/features/databases/components/DatabaseUsersPanel.vue'
import { useServerDatabaseTasks } from '@/features/databases/composables/useServerDatabaseTasks'
import { dropDatabase } from '@/features/databases/managementApi'
import { describeOperation, isActiveTask } from '@/features/databases/managementTypes'
import DatabaseBrowserPanel from '@/features/databases/components/DatabaseBrowserPanel.vue'
import type {
  DatabaseBrowseKind,
  DatabaseEngine,
  DatabaseRowFilter,
  ServerDatabaseBrowseReadyPayload,
} from '@/features/databases/types'
import { formatRelativeTime } from '@/lib/format'
import { toastApiError } from '@/lib/api-error'
import {
  fetchServerDatabaseRows,
  fetchServerDatabases,
  fetchServerDatabaseTables,
  fetchServerServices,
} from '@/features/servers/api'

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

type BrowseStep = 'databases' | 'tables' | 'rows'

const step = ref<BrowseStep>('databases')
const selectedEngine = ref<DatabaseEngine>('postgresql')
const selectedDatabase = ref<string | null>(null)
const selectedTable = ref<string | null>(null)
const availableEngines = ref<DatabaseEngine[]>([])

const { rowPage, rowFilters, resetRowQuery, rowQueryKey, matchesRowPayload } = useDatabaseRowQuery()

const currentKind = computed((): DatabaseBrowseKind => step.value)

function matchesReadyPayload(payload: ServerDatabaseBrowseReadyPayload): boolean {
  if (payload.kind !== currentKind.value) {
    return false
  }

  if (step.value !== 'rows') {
    return true
  }

  return matchesRowPayload(payload.page, payload.filters)
}

const {
  data,
  isLoading,
  isFetching,
  errorMessage,
  showReadyFlash,
  load,
  handleRefresh,
  handleBrowseReady,
  stopPolling,
} = useDatabaseBrowser({
  buildRequestKey: () => [
    serverId.value,
    selectedEngine.value,
    step.value,
    selectedDatabase.value ?? '',
    selectedTable.value ?? '',
    rowQueryKey(),
  ].join(':'),
  fetchBrowse: async (refresh) => {
    if (step.value === 'databases') {
      return fetchServerDatabases(serverId.value, { engine: selectedEngine.value, refresh })
    }

    if (step.value === 'tables' && selectedDatabase.value !== null) {
      return fetchServerDatabaseTables(serverId.value, selectedDatabase.value, {
        engine: selectedEngine.value,
        refresh,
      })
    }

    if (step.value === 'rows' && selectedDatabase.value !== null && selectedTable.value !== null) {
      return fetchServerDatabaseRows(serverId.value, selectedDatabase.value, selectedTable.value, {
        engine: selectedEngine.value,
        refresh,
        page: rowPage.value,
        limit: 50,
        filter: rowFilters.value,
      })
    }

    throw new Error('Invalid browse state')
  },
  matchesReadyPayload: payload => matchesReadyPayload(payload as ServerDatabaseBrowseReadyPayload),
  defaultErrorMessage: 'Unable to browse database.',
})

useServerDatabasesChannel(serverId, {
  onServerDatabaseReady: handleBrowseReady,
  onServerDatabasesChanged: () => void reloadTasks(),
})

const view = ref('browse')
const createKind = ref<'database' | 'user'>('database')
const isCreateOpen = ref(false)
const isDropOpen = ref(false)
const usersRefreshKey = ref(0)
const knownDatabases = ref<string[]>([])

const { operations, backups, reload: reloadTasks } = useServerDatabaseTasks(serverId, () => {
  usersRefreshKey.value += 1

  if (step.value === 'databases') {
    void load(true)
  }
})

// Running work, anything that failed, and restores: those say where the old data is.
const recentOperations = computed(() => operations.value
  .filter(operation => isActiveTask(operation) || operation.status === 'failed' || operation.keptAs !== null)
  .slice(0, 3))

watch(data, (next) => {
  if (next?.kind === 'databases' && next.status === 'ready') {
    knownDatabases.value = next.databases
  }
})

function openCreate(kind: 'database' | 'user'): void {
  createKind.value = kind
  isCreateOpen.value = true
}

async function confirmDrop(): Promise<void> {
  const database = selectedDatabase.value

  if (database === null) {
    return
  }

  try {
    await dropDatabase(serverId.value, selectedEngine.value, database)
    toast.success(`Dropping ${database}.`)
    navigateDatabases()
    void reloadTasks()
  } catch (error) {
    toastApiError('Unable to drop the database.', error)
  }
}

async function loadEngines(): Promise<void> {
  const services = await fetchServerServices(serverId.value)
  const engines: DatabaseEngine[] = []

  if (services.some(service => service.key === 'postgresql' && service.installed)) {
    engines.push('postgresql')
  }

  if (services.some(service => service.key === 'mysql' && service.installed)) {
    engines.push('mysql')
  }

  availableEngines.value = engines

  if (engines.length > 0 && ! engines.includes(selectedEngine.value)) {
    selectedEngine.value = engines[0]
  }
}

function silentRowLoad(): void {
  void load(false, data.value?.status === 'ready' && step.value === 'rows')
}

function navigateDatabases(): void {
  step.value = 'databases'
  selectedDatabase.value = null
  selectedTable.value = null
  resetRowQuery()
  stopPolling()
  void load(false)
}

function navigateTables(): void {
  step.value = 'tables'
  selectedTable.value = null
  resetRowQuery()
  stopPolling()
  void load(false)
}

function selectDatabase(name: string): void {
  selectedDatabase.value = name
  step.value = 'tables'
  resetRowQuery()
  stopPolling()
  void load(false)
}

function selectTable(name: string): void {
  selectedTable.value = name
  step.value = 'rows'
  resetRowQuery()
  stopPolling()
  void load(false)
}

function handleChangePage(page: number): void {
  rowPage.value = page
  stopPolling()
  silentRowLoad()
}

function handleApplyFilters(filters: DatabaseRowFilter[]): void {
  rowFilters.value = filters
  rowPage.value = 1
  stopPolling()
  silentRowLoad()
}

watch(selectedEngine, () => {
  navigateDatabases()
})

onMounted(async () => {
  await loadEngines()

  if (availableEngines.value.length > 0) {
    void load(false)
  }
})
</script>

<template>
  <div class="space-y-4 animate-page-in motion-reduce:animate-none">
    <!-- The page already carries the production banner; a second red banner here
         drowned it out. Keep the useful part as a note. -->
    <p v-if="isProduction" class="text-sm text-muted-foreground" data-testid="database-production-note">
      Browsing is read-only, but this is production data and may include personal or secret values.
    </p>

    <div v-if="availableEngines.length === 0" class="panel p-4 text-sm text-muted-foreground">
      Install PostgreSQL or MySQL on this server to manage databases here.
    </div>

    <template v-else>
      <div v-if="availableEngines.length > 1" class="flex max-w-xs flex-col gap-2">
        <Label for="db-engine">Engine</Label>
        <Select v-model="selectedEngine">
          <SelectTrigger id="db-engine">
            <SelectValue placeholder="Select engine" />
          </SelectTrigger>
          <SelectContent>
            <SelectItem value="postgresql">
              PostgreSQL
            </SelectItem>
            <SelectItem value="mysql">
              MySQL
            </SelectItem>
          </SelectContent>
        </Select>
      </div>

      <ul v-if="recentOperations.length > 0" class="panel divide-y" data-testid="database-operations">
        <li v-for="operation in recentOperations" :key="operation.id" class="p-4 text-sm">
          <p class="flex flex-wrap items-center gap-2">
            <DatabaseTaskStatusBadge :status="operation.status" />
            <span class="font-medium">{{ describeOperation(operation) }}</span>
            <span class="text-muted-foreground">{{ formatRelativeTime(operation.createdAt) }}</span>
          </p>
          <p v-if="operation.error" class="mt-1 whitespace-pre-wrap break-words text-destructive">
            {{ operation.error }}
          </p>
          <p v-else-if="operation.keptAs && operation.status === 'succeeded'" class="mt-1 text-muted-foreground">
            The previous data is in <span class="font-mono text-foreground">{{ operation.keptAs }}</span>. Drop it when you no longer need it.
          </p>
        </li>
      </ul>

      <Tabs v-model="view">
        <TabsList>
          <TabsTrigger value="browse">
            Browse
          </TabsTrigger>
          <TabsTrigger value="users">
            Users
          </TabsTrigger>
          <TabsTrigger value="backups">
            Backups
          </TabsTrigger>
        </TabsList>

        <TabsContent value="browse" class="mt-4 space-y-4">
          <div v-if="canManage" class="flex justify-end">
            <Button v-if="selectedDatabase === null" type="button" size="sm" data-testid="create-database" @click="openCreate('database')">
              Create database
            </Button>
            <Button v-else type="button" size="sm" variant="outline" data-testid="drop-database" @click="isDropOpen = true">
              Drop {{ selectedDatabase }}
            </Button>
          </div>
          <DatabaseBrowserPanel
            :data="data"
            :is-loading="isLoading"
            :is-fetching="isFetching"
            :error-message="errorMessage"
            :show-ready-flash="showReadyFlash"
            :kind="currentKind"
            :database-label="selectedDatabase"
            :table-label="selectedTable"
            :row-page="rowPage"
            :row-filters="rowFilters"
            @refresh="handleRefresh"
            @select-database="selectDatabase"
            @select-table="selectTable"
            @navigate-databases="navigateDatabases"
            @navigate-tables="navigateTables"
            @change-page="handleChangePage"
            @apply-filters="handleApplyFilters"
          />
        </TabsContent>

        <TabsContent value="users" class="mt-4">
          <DatabaseUsersPanel
            v-if="view === 'users'"
            :server-id="serverId"
            :engine="selectedEngine"
            :can-manage="canManage"
            :refresh-key="usersRefreshKey"
            @add="openCreate('user')"
            @queued="reloadTasks"
          />
        </TabsContent>

        <TabsContent value="backups" class="mt-4">
          <DatabaseBackupsPanel
            v-if="view === 'backups'"
            :server-id="serverId"
            :engine="selectedEngine"
            :can-manage="canManage"
            :is-production="isProduction"
            :databases="knownDatabases"
            :backups="backups"
            @changed="reloadTasks"
          />
        </TabsContent>
      </Tabs>

      <CreateDatabaseSheet
        v-model:open="isCreateOpen"
        :server-id="serverId"
        :engine="selectedEngine"
        :kind="createKind"
        :databases="knownDatabases"
        @queued="reloadTasks"
      />
      <ConfirmDestructiveDialog
        v-if="selectedDatabase !== null"
        v-model:open="isDropOpen"
        title="Drop database"
        :description="`All data in ${selectedDatabase} is deleted from the server. Only a backup can bring it back.`"
        :confirm-text="selectedDatabase"
        confirm-button-label="Drop database"
        @confirm="confirmDrop"
      />
    </template>
  </div>
</template>
