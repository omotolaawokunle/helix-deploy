<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { ChevronRightIcon } from '@lucide/vue'
import { usePageTrail, type Breadcrumb } from '@/composables/useBreadcrumbs'

const route = useRoute()
const pageTrail = usePageTrail()

// Pages without a trail of their own (the top-level lists) show their title.
const crumbs = computed<readonly Breadcrumb[]>(() => {
  if (pageTrail.value !== null && pageTrail.value.length > 0) {
    return pageTrail.value
  }

  return [{ label: String(route.meta.title ?? 'HelixDeploy') }]
})
</script>

<template>
  <nav aria-label="Breadcrumb" class="min-w-0">
    <ol class="flex min-w-0 items-center gap-1.5 text-sm" data-testid="breadcrumbs">
      <li
        v-for="(crumb, index) in crumbs"
        :key="`${index}-${crumb.label}`"
        class="flex min-w-0 items-center gap-1.5"
        :class="index < crumbs.length - 1 ? 'hidden sm:flex' : ''"
      >
        <RouterLink
          v-if="crumb.to !== undefined && index < crumbs.length - 1"
          :to="crumb.to"
          class="truncate rounded-sm text-muted-foreground transition-colors hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
        >
          {{ crumb.label }}
        </RouterLink>
        <span
          v-else
          class="truncate"
          :class="index === crumbs.length - 1 ? 'font-medium text-foreground' : 'text-muted-foreground'"
          :aria-current="index === crumbs.length - 1 ? 'page' : undefined"
        >
          {{ crumb.label }}
        </span>
        <ChevronRightIcon
          v-if="index < crumbs.length - 1"
          class="size-3.5 shrink-0 text-muted-foreground"
          aria-hidden="true"
        />
      </li>
    </ol>
  </nav>
</template>
