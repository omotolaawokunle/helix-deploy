<script setup lang="ts">
import { computed, ref, toRef } from 'vue'
import { RouterLink } from 'vue-router'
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
import type { DatabaseBrowseResponse, DatabaseRowQueryParams } from '@/features/databases/types'
import { fetchSiteDatabaseRows, fetchSiteDatabaseTables } from '@/features/sites/api'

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

const tableList = useBrowseResult({
  key: () => siteId.value,
  fetch: refresh => fetchSiteDatabaseTables(siteId.value, { refresh }),
  errorSummary: 'Unable to open the database of this site.',
})
const readySignal = ref(0)

const tables = computed(() => tableList.data.value?.tableDetails ?? [])
const database = computed(() => tableList.data.value?.database ?? 'Database')
const needsConfiguration = computed(() => /^(Missing required environment variable|Unsupported database connection type)/.test(tableList.error.value ?? ''))

function fetchRows(query: DatabaseRowQueryParams, refresh: boolean): Promise<DatabaseBrowseResponse> {
  return fetchSiteDatabaseRows(siteId.value, table.value!, { refresh, ...query })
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

      <DatabaseWorkspace :current="table ?? database">
        <template #nav>
          <div class="border-b p-2">
            <DatabaseNavLink :to="linkTo({})" :icon="DatabaseIcon" :label="database" :is-current="table === null" is-name />
          </div>
          <DatabaseTableNav
            :tables="tables"
            :is-loading="tableList.isBusy.value && tableList.data.value === null"
            :selected="table"
            :link-to="name => linkTo({ table: name })"
          />
        </template>

        <DatabaseRowsPane
          v-if="table !== null && tableList.error.value === null"
          :key="table"
          :table="table"
          :row-estimate="tables.find(entry => entry.name === table)?.rowEstimate ?? null"
          :fetch-rows="fetchRows"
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
          :link-to="name => linkTo({ table: name })"
          @refresh="tableList.refresh"
        />
      </DatabaseWorkspace>

    </template>
  </div>
</template>
