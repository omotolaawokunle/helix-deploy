<script setup lang="ts">
import type { Component } from 'vue'
import { RouterLink, type RouteLocationRaw } from 'vue-router'

defineProps<{
  to: RouteLocationRaw
  icon: Component
  label: string
  isCurrent: boolean
  /** Short note at the end of the line, such as a row count. */
  note?: string | null
  isName?: boolean
}>()
</script>

<template>
  <RouterLink
    :to="to"
    :title="label"
    :aria-current="isCurrent ? 'page' : undefined"
    class="flex h-9 items-center gap-2 rounded-md px-2 text-sm text-sidebar-foreground outline-none transition-colors duration-150 hover:bg-sidebar-accent focus-visible:ring-3 focus-visible:ring-ring/50 lg:h-7"
    :class="isCurrent && 'bg-sidebar-accent font-medium text-sidebar-accent-foreground'"
  >
    <component :is="icon" class="size-3.5 shrink-0 text-muted-foreground" aria-hidden="true" />
    <span class="min-w-0 flex-1 truncate" :class="isName && 'font-mono text-xs'">{{ label }}</span>
    <span v-if="note" class="shrink-0 text-xs font-normal text-muted-foreground tabular-nums">{{ note }}</span>
  </RouterLink>
</template>
