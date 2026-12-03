<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink, type RouteLocationRaw } from 'vue-router'
import { RefreshCwIcon } from '@lucide/vue'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import DatabasePane from '@/features/databases/components/DatabasePane.vue'
import DatabasePaneMessage from '@/features/databases/components/DatabasePaneMessage.vue'
import { DATABASE_ENGINE_LABELS, type DatabaseBackup } from '@/features/databases/managementTypes'
import type { DatabaseEngine } from '@/features/databases/types'
import { formatRelativeTime } from '@/lib/format'

const props = defineProps<{
  engine: DatabaseEngine
  databases: string[]
  backups: DatabaseBackup[]
  /** False when older backups exist that were not loaded, so "Never" would be a guess. */
  hasAllBackups: boolean
  isLoaded: boolean
  isBusy: boolean
  isSlow: boolean
  error: string | null
  canManage: boolean
  linkTo: (database: string) => RouteLocationRaw
}>()

const emit = defineEmits<{ refresh: []; create: [] }>()

const lastBackups = computed(() => {
  const latest = new Map<string, string>()

  for (const backup of props.backups) {
    if (backup.engine === props.engine && backup.status === 'succeeded' && backup.createdAt > (latest.get(backup.database) ?? '')) {
      latest.set(backup.database, backup.createdAt)
    }
  }

  return latest
})

function lastBackup(database: string): string {
  const at = lastBackups.value.get(database)

  return at !== undefined ? formatRelativeTime(at) : props.hasAllBackups ? 'Never' : ''
}
</script>

<template>
  <DatabasePane title="Databases">
    <template #detail>
      <span v-if="isSlow" role="status">Still waiting for the server.</span>
      <template v-else>
        {{ DATABASE_ENGINE_LABELS[engine] }}<template v-if="isLoaded && error === null">
          on this server, {{ databases.length }} in total
        </template>
      </template>
    </template>
    <template #actions>
      <Button v-if="canManage" type="button" size="sm" data-testid="create-database" @click="emit('create')">
        Create database
      </Button>
      <Button type="button" size="icon-sm" variant="ghost" :disabled="isBusy" aria-label="Refresh databases" title="Refresh databases" @click="emit('refresh')">
        <RefreshCwIcon :class="isBusy && 'animate-spin motion-reduce:animate-none'" aria-hidden="true" />
      </Button>
    </template>

    <DatabasePaneMessage v-if="error !== null" title="Unable to list the databases" :description="error" action-label="Try again" is-error @action="emit('refresh')" />
    <div v-else-if="!isLoaded" class="space-y-5 p-4" role="status">
      <span class="sr-only">Loading databases</span>
      <div v-for="width in ['w-40', 'w-28', 'w-48', 'w-32']" :key="width" class="flex justify-between">
        <Skeleton class="h-4" :class="width" />
        <Skeleton class="h-4 w-20" />
      </div>
    </div>
    <DatabasePaneMessage
      v-else-if="databases.length === 0"
      title="No databases yet"
      description="Create one for your app. You can create its user at the same time."
    />
    <table v-else class="w-full text-sm" data-testid="database-list">
      <thead class="sticky top-0 z-10 bg-card shadow-[inset_0_-1px_0_oklch(var(--border))]">
        <tr class="text-xs text-muted-foreground">
          <th scope="col" class="h-9 pl-4 pr-2 text-left font-medium">
            Name
          </th>
          <th scope="col" class="h-9 pl-2 pr-4 text-right font-medium">
            Last backup
          </th>
        </tr>
      </thead>
      <tbody class="divide-y">
        <tr v-for="database in databases" :key="database" class="transition-colors hover:bg-muted/50">
          <td class="max-w-0 p-0">
            <RouterLink :to="linkTo(database)" class="block truncate py-2.5 pl-4 pr-2 font-mono outline-none hover:underline focus-visible:underline focus-visible:ring-3 focus-visible:ring-inset focus-visible:ring-ring/50" :title="database">
              {{ database }}
            </RouterLink>
          </td>
          <td class="w-40 whitespace-nowrap pl-2 pr-4 text-right text-muted-foreground tabular-nums">
            {{ lastBackup(database) }}
          </td>
        </tr>
      </tbody>
    </table>
  </DatabasePane>
</template>
