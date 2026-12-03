<script setup lang="ts">
import { computed, ref, toRef } from 'vue'
import { RouterLink, type RouteLocationRaw } from 'vue-router'
import { DatabaseIcon } from '@lucide/vue'
import { Button } from '@/components/ui/button'
import { useServerDatabasesChannel } from '@/composables/useServerDatabasesChannel'
import DatabaseNavLink from '@/features/databases/components/DatabaseNavLink.vue'
import DatabaseRowsPane from '@/features/databases/components/DatabaseRowsPane.vue'
import DatabaseTableNav from '@/features/databases/components/DatabaseTableNav.vue'
import DatabaseTablesPane from '@/features/databases/components/DatabaseTablesPane.vue'
import DatabaseWorkspace from '@/features/databases/components/DatabaseWorkspace.vue'
import { useBrowseResult } from '@/features/databases/composables/useBrowseResult'
import { useDatabaseLocation } from '@/features/databases/composables/useDatabaseLocation'
import { schemaOf, tableLabel, type DatabaseBrowseResponse, type DatabaseRowQueryParams, type DatabaseTableDetail, type DatabaseTableRead } from '@/features/databases/types'
import { fetchSiteDatabaseTables, readSiteDatabaseTable } from '@/features/sites/api'

interface Props {
  siteId: string
  serverId: string
  isProduction?: boolean
}

const props = withDefaults(defineProps<Props>(), {
  isProduction: false,
})

const siteId = toRef(props, 'siteId')
const serverId = toRef(props, 'serverId')
const { location, linkTo } = useDatabaseLocation()
const table = computed(() => location.value.table)
const schema = computed(() => location.value.schema)

const tableList = useBrowseResult({
  key: () => siteId.value,
  fetch: refresh => fetchSiteDatabaseTables(siteId.value, { refresh }),
  errorSummary: 'Unable to open the database of this site.',
})
const readySignal = ref(0)

const tables = computed(() => tableList.data.value?.tableDetails ?? [])
const database = computed(() => tableList.data.value?.database ?? 'Database')
const needsConfiguration = computed(() => /^(Missing required environment variable|Unsupported database connection type)/.test(tableList.error.value ?? ''))

const openTable = computed(() => tables.value.find(entry => entry.name === table.value && schemaOf(entry) === schema.value))

function linkToTable(entry: DatabaseTableDetail): RouteLocationRaw {
  return linkTo({ schema: schemaOf(entry), table: entry.name })
}

function readTable(read: DatabaseTableRead, query: DatabaseRowQueryParams, refresh: boolean): Promise<DatabaseBrowseResponse> {
  return readSiteDatabaseTable(siteId.value, table.value!, read, { refresh, schema: schema.value, ...query })
}

useServerDatabasesChannel(serverId, {
  onSiteDatabaseReady: (payload) => {
    if (payload.siteId === siteId.value) {
      tableList.poke()
      readySignal.value += 1
    }
  },
})
</script>

<template>
  <div class="space-y-4">
    <div v-if="needsConfiguration" class="panel px-6 py-12" data-testid="database-not-configured">
      <h2 class="text-sm font-medium">
        This site has no database connection yet
      </h2>
      <p class="mt-1 max-w-prose text-sm text-muted-foreground">
        {{ tableList.error.value }} HelixDeploy connects with the site's own
        <code class="font-mono text-foreground">DB_CONNECTION</code>, <code class="font-mono text-foreground">DB_HOST</code>,
        <code class="font-mono text-foreground">DB_DATABASE</code>, <code class="font-mono text-foreground">DB_USERNAME</code> and
        <code class="font-mono text-foreground">DB_PASSWORD</code>.
      </p>
      <div class="mt-4 flex flex-wrap gap-2">
        <Button as-child size="sm">
          <RouterLink :to="{ name: 'server-site-detail', params: { id: serverId, siteId }, query: { tab: 'env-vars' } }">
            Set environment variables
          </RouterLink>
        </Button>
        <Button type="button" size="sm" variant="outline" :disabled="tableList.isBusy.value" @click="tableList.refresh">
          Check again
        </Button>
      </div>
    </div>

    <template v-else>
      <!-- The page already carries the production banner; a second red banner here
           drowned it out. Keep the useful part as a note. -->
      <p v-if="isProduction" class="text-sm text-muted-foreground" data-testid="database-production-note">
        Browsing is read-only, but this is production data and may include personal or secret values.
      </p>

      <DatabaseWorkspace :current="table === null ? database : tableLabel(table, schema)">
        <template #nav>
          <div class="border-b p-2">
            <DatabaseNavLink :to="linkTo({})" :icon="DatabaseIcon" :label="database" :is-current="table === null" is-name />
          </div>
          <DatabaseTableNav
            :tables="tables"
            :is-loading="tableList.isBusy.value && tableList.data.value === null"
            :selected="openTable"
            :link-to="linkToTable"
          />
        </template>

        <DatabaseRowsPane
          v-if="table !== null && tableList.error.value === null"
          :key="JSON.stringify([schema, table])"
          :table="table"
          :schema="schema"
          :row-estimate="openTable?.rowEstimate ?? null"
          :read-table="readTable"
          :ready-signal="readySignal"
        />
        <DatabaseTablesPane
          v-else
          :database="database"
          :engine="tableList.data.value?.engine ?? null"
          :tables="tables"
          :is-loaded="tableList.data.value !== null"
          :is-busy="tableList.isBusy.value"
          :is-slow="tableList.isSlow.value"
          :error="tableList.error.value"
          :link-to="linkToTable"
          @refresh="tableList.refresh"
        />
      </DatabaseWorkspace>

    </template>
  </div>
</template>
