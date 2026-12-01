<script lang="ts" setup>
import type { ToasterProps } from 'vue-sonner'
import { computed } from 'vue'

import {
  CircleCheckIcon,
  InfoIcon,
  Loader2Icon,
  OctagonXIcon,
  TriangleAlertIcon,
  XIcon,
} from '@lucide/vue'
import { Toaster as Sonner } from 'vue-sonner'
import { useTheme } from '@/composables/useTheme'
import { cn } from '@/lib/utils'

const props = withDefaults(defineProps<ToasterProps>(), {
  // Bottom-right keeps toasts clear of the header and page actions, and away from
  // the left-hand sidebar.
  position: 'bottom-right',
  // Gives error/success/warning toasts their own colours (mapped to our tokens below)
  // so a failure doesn't look like a routine notice.
  richColors: true,
  closeButton: true,
  // Top-right, away from the leading status icon and where people look to dismiss.
  closeButtonPosition: 'top-right',
  duration: 5000,
  visibleToasts: 4,
})

const { resolvedTheme } = useTheme()

const mergedToastOptions = computed(() => ({
  ...props.toastOptions,
  classes: {
    // No overflow-hidden: the close button sits on the corner, half outside the toast,
    // and clipping it left a sliver. break-words below keeps long text inside.
    toast: 'rounded-2xl max-w-[min(24rem,calc(100vw-2rem))]',
    title: 'break-words [overflow-wrap:anywhere]',
    // Rich colours would tint the description too; long reasons read better neutral.
    description: 'break-words [overflow-wrap:anywhere] !text-foreground/80',
    ...props.toastOptions?.classes,
  },
}))

// Toast tints in the template are mixed in oklab, not oklch: white carries an explicit
// hue of 0 in oklch, so an oklch mix swings green and amber toward pink.

const sonnerProps = computed(() => {
  const { toastOptions, ...rest } = props
  return { ...rest, theme: props.theme ?? resolvedTheme.value }
})
</script>

<template>
  <Sonner
    :class="cn('toaster group', props.class)"
    :style="{
      '--normal-bg': 'oklch(var(--popover))',
      '--normal-text': 'oklch(var(--popover-foreground))',
      '--normal-border': 'oklch(var(--border))',
      '--border-radius': 'var(--radius)',
      '--gray2': 'color-mix(in oklab, oklch(var(--popover)) 90%, transparent)',
      '--gray3': 'oklch(var(--border))',
      '--gray4': 'oklch(var(--border))',
      '--gray5': 'oklch(var(--border))',
      '--gray12': 'oklch(var(--popover-foreground))',
      '--error-bg': 'color-mix(in oklab, oklch(var(--destructive)) 8%, oklch(var(--popover)))',
      '--error-border': 'color-mix(in oklab, oklch(var(--destructive)) 40%, oklch(var(--popover)))',
      '--error-text': 'oklch(var(--destructive))',
      '--success-bg': 'color-mix(in oklab, oklch(0.63 0.17 150) 8%, oklch(var(--popover)))',
      '--success-border': 'color-mix(in oklab, oklch(0.63 0.17 150) 40%, oklch(var(--popover)))',
      '--success-text': 'oklch(0.55 0.15 150)',
      '--warning-bg': 'color-mix(in oklab, oklch(0.77 0.16 75) 10%, oklch(var(--popover)))',
      '--warning-border': 'color-mix(in oklab, oklch(0.77 0.16 75) 45%, oklch(var(--popover)))',
      '--warning-text': 'oklch(0.6 0.14 65)',
      '--info-bg': 'oklch(var(--popover))',
      '--info-border': 'oklch(var(--border))',
      '--info-text': 'oklch(var(--popover-foreground))',
    }"
    :toast-options="mergedToastOptions"
    v-bind="sonnerProps"
  >
    <template #success-icon>
      <CircleCheckIcon class="size-4" />
    </template>
    <template #info-icon>
      <InfoIcon class="size-4" />
    </template>
    <template #warning-icon>
      <TriangleAlertIcon class="size-4" />
    </template>
    <template #error-icon>
      <OctagonXIcon class="size-4" />
    </template>
    <template #loading-icon>
      <div>
        <Loader2Icon class="size-4 animate-spin" />
      </div>
    </template>
    <template #close-icon>
      <XIcon class="size-4" />
    </template>
  </Sonner>
</template>
