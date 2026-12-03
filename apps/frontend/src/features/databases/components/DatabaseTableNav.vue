<script setup lang="ts">
import { computed, ref } from 'vue'
import type { RouteLocationRaw } from 'vue-router'
import { EyeIcon, SearchIcon, Table2Icon } from '@lucide/vue'
import { Input } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/skeleton'
import DatabaseNavLink from '@/features/databases/components/DatabaseNavLink.vue'
import { formatShortCount, type DatabaseTableDetail } from '@/features/databases/types'

const props = defineProps<{
  tables: DatabaseTableDetail[]
  isLoading: boolean
  selected: string | null
  linkTo: (table: string) => RouteLocationRaw
}>()

const search = ref('')
const matches = computed(() => {
  const wanted = search.value.trim().toLowerCase()

  return wanted === '' ? props.tables : props.tables.filter(table => table.name.toLowerCase().includes(wanted))
})
</script>

<template>
  <div class="flex min-h-0 flex-1 flex-col">
    <div v-if="tables.length > 0" class="relative p-2">
      <SearchIcon class="pointer-events-none absolute left-[1.125rem] top-1/2 size-3.5 -translate-y-1/2 text-muted-foreground" aria-hidden="true" />
      <Input v-model="search" type="search" class="bg-background pl-8" placeholder="Find a table" aria-label="Find a table" autocomplete="off" spellcheck="false" data-testid="table-search" />
    </div>

    <nav class="min-h-0 flex-1 overflow-y-auto overscroll-contain px-2 pb-2" aria-label="Tables" data-testid="table-nav">
      <div v-if="isLoading" class="space-y-2 p-2" role="status">
        <span class="sr-only">Loading tables</span>
        <Skeleton v-for="width in ['w-32', 'w-24', 'w-36', 'w-28', 'w-20']" :key="width" class="h-4" :class="width" />
      </div>
      <p v-else-if="tables.length > 0 && matches.length === 0" class="px-2 py-1 text-sm text-muted-foreground">
        No table is named like that.
      </p>
      <ul v-else>
        <li v-for="table in matches" :key="table.name">
          <DatabaseNavLink
            :to="linkTo(table.name)"
            :icon="table.isView ? EyeIcon : Table2Icon"
            :label="table.name"
            :is-current="table.name === selected"
            :note="table.rowEstimate === null ? null : formatShortCount(table.rowEstimate)"
            is-name
          />
        </li>
      </ul>
    </nav>
  </div>
</template>
