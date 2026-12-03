<script setup lang="ts">
/** The open part of the workspace: a title with its actions, and a body that scrolls. */
defineProps<{
  title: string
  /** Names from the database are shown in the data font. */
  isName?: boolean
}>()
</script>

<template>
  <header class="flex shrink-0 flex-wrap items-center gap-x-4 gap-y-2 border-b px-4 py-2.5">
    <div class="min-w-0 flex-1 basis-40">
      <h2 class="truncate text-sm font-medium" :class="isName && 'font-mono'" :title="title">
        {{ title }}
      </h2>
      <p class="min-h-4 text-xs text-muted-foreground tabular-nums">
        <slot name="detail" />
      </p>
    </div>
    <div v-if="$slots.actions" class="flex flex-wrap items-center gap-2">
      <slot name="actions" />
    </div>
  </header>
  <slot name="toolbar" />
  <!-- `relative` keeps screen reader labels inside wide tables from widening the page. -->
  <div class="relative min-h-0 flex-1 overflow-auto overscroll-contain">
    <slot />
  </div>
  <slot name="footer" />
</template>
