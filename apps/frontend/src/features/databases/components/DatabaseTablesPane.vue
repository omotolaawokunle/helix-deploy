<script setup lang="ts">
import { computed, ref } from 'vue'
import { RouterLink, type RouteLocationRaw } from 'vue-router'
import { ArrowDownIcon, ArrowUpIcon, RefreshCwIcon } from '@lucide/vue'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import DatabasePane from '@/features/databases/components/DatabasePane.vue'
import DatabasePaneMessage from '@/features/databases/components/DatabasePaneMessage.vue'
import { DATABASE_ENGINE_LABELS, formatBytes } from '@/features/databases/managementTypes'
import { formatCount, schemaOf, tableLabel, type DatabaseEngine, type DatabaseTableDetail } from '@/features/databases/types'

type SortKey = 'name' | 'rowEstimate' | 'sizeBytes'

const props = defineProps<{
  database: string
  engine: DatabaseEngine | null
  tables: DatabaseTableDetail[]
  isLoaded: boolean
  isBusy: boolean
  isSlow: boolean
  error: string | null
  linkTo: (table: DatabaseTableDetail) => RouteLocationRaw
}>()

defineEmits<{ refresh: [] }>()

const COLUMNS: Array<{ key: SortKey; label: string; class: string }> = [
  { key: 'name', label: 'Table', class: 'pl-4 text-left' },
  { key: 'rowEstimate', label: 'Rows, estimated', class: 'pr-4 text-right sm:pr-2' },
  { key: 'sizeBytes', label: 'Size', class: 'hidden pr-4 text-right sm:table-cell' },
]

const sortKey = ref<SortKey>('name')
const descending = ref(false)

const label = (table: DatabaseTableDetail): string => tableLabel(table.name, schemaOf(table))

/** The default schema comes first, as in the list next to this. */
function byName(left: DatabaseTableDetail, right: DatabaseTableDetail): number {
  return (schemaOf(left) ?? '').localeCompare(schemaOf(right) ?? '') || left.name.localeCompare(right.name)
}

const sorted = computed(() => {
  const key = sortKey.value
  const direction = descending.value ? -1 : 1

  return [...props.tables].sort((left, right) => key === 'name'
    ? direction * byName(left, right)
    : direction * ((left[key] ?? -1) - (right[key] ?? -1)) || byName(left, right))
})

const summary = computed(() => {
  const views = props.tables.filter(table => table.isView).length
  const count = props.tables.length - views
  const size = props.tables.reduce((sum, table) => sum + (table.sizeBytes ?? 0), 0)

  return [
    props.engine === null ? null : DATABASE_ENGINE_LABELS[props.engine],
    `${count} ${count === 1 ? 'table' : 'tables'}`,
    views === 0 ? null : `${views} ${views === 1 ? 'view' : 'views'}`,
    size === 0 ? null : formatBytes(size),
  ].filter(part => part !== null).join(', ')
})

function sortBy(key: SortKey): void {
  // Sizes are most useful from large to small, names from A to Z.
  descending.value = sortKey.value === key ? !descending.value : key !== 'name'
  sortKey.value = key
}
</script>

<template>
  <DatabasePane :title="database" is-name>
    <template #detail>
      <template v-if="isLoaded && error === null">
        {{ summary }}
      </template>
      <span v-else-if="isSlow" role="status">Still waiting for the server.</span>
    </template>
    <template #actions>
      <slot name="actions" />
      <Button type="button" size="icon-sm" variant="ghost" :disabled="isBusy" aria-label="Refresh tables" title="Refresh tables" @click="$emit('refresh')">
        <RefreshCwIcon :class="isBusy && 'animate-spin motion-reduce:animate-none'" aria-hidden="true" />
      </Button>
    </template>

    <DatabasePaneMessage v-if="error !== null" title="Unable to list the tables" :description="error" action-label="Try again" is-error @action="$emit('refresh')" />
    <div v-else-if="!isLoaded" class="space-y-4 p-4" role="status">
      <span class="sr-only">Loading tables</span>
      <div v-for="width in ['w-40', 'w-28', 'w-48', 'w-32', 'w-36', 'w-24']" :key="width" class="flex justify-between">
        <Skeleton class="h-4" :class="width" />
        <Skeleton class="h-4 w-16" />
      </div>
    </div>
    <DatabasePaneMessage
      v-else-if="tables.length === 0"
      title="This database is empty"
      description="Tables show here after your app runs its migrations, or after you restore a backup."
    />
    <table v-else class="w-full text-sm" data-testid="tables-overview">
      <thead class="sticky top-0 z-10 bg-card shadow-[inset_0_-1px_0_oklch(var(--border))]">
        <tr>
          <th
            v-for="column in COLUMNS"
            :key="column.key"
            scope="col"
            class="h-9 px-2 font-medium"
            :class="column.class"
            :aria-sort="sortKey === column.key ? (descending ? 'descending' : 'ascending') : 'none'"
          >
            <button type="button" class="inline-flex items-center gap-1 rounded-sm text-xs text-muted-foreground outline-none transition-colors hover:text-foreground focus-visible:ring-3 focus-visible:ring-ring/50" @click="sortBy(column.key)">
              {{ column.label }}
              <component :is="descending ? ArrowDownIcon : ArrowUpIcon" v-if="sortKey === column.key" class="size-3" aria-hidden="true" />
            </button>
          </th>
        </tr>
      </thead>
      <tbody class="divide-y">
        <tr v-for="table in sorted" :key="label(table)" class="transition-colors hover:bg-muted/50">
          <td class="max-w-0 p-0">
            <RouterLink :to="linkTo(table)" class="block truncate py-2 pl-4 pr-2 font-mono text-xs outline-none hover:underline focus-visible:underline focus-visible:ring-3 focus-visible:ring-inset focus-visible:ring-ring/50" :title="label(table)">
              <span v-if="schemaOf(table) !== null" class="text-muted-foreground">{{ schemaOf(table) }}.</span>{{ table.name }}<span v-if="table.isView" class="ml-2 font-sans text-muted-foreground">view</span>
            </RouterLink>
          </td>
          <td class="w-32 whitespace-nowrap pl-2 pr-4 text-right sm:w-36 sm:pr-2 text-muted-foreground tabular-nums">
            {{ table.rowEstimate === null ? '' : formatCount(table.rowEstimate) }}
          </td>
          <td class="hidden w-24 whitespace-nowrap pl-2 sm:table-cell pr-4 text-right text-muted-foreground tabular-nums">
            {{ table.sizeBytes === null ? '' : formatBytes(table.sizeBytes) }}
          </td>
        </tr>
      </tbody>
    </table>
  </DatabasePane>
</template>
