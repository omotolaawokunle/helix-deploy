<script setup lang="ts">
import { computed, onUnmounted, ref, watch } from 'vue'
import { ConstructionIcon } from '@lucide/vue'
import { toast } from 'vue-sonner'
import ProductionWarningBanner from '@/components/common/ProductionWarningBanner.vue'
import { Button } from '@/components/ui/button'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import {
  Sheet,
  SheetBody,
  SheetContent,
  SheetDescription,
  SheetFooter,
  SheetHeader,
  SheetTitle,
} from '@/components/ui/sheet'
import { fetchSite, updateSiteMaintenance } from '@/features/sites/api'
import { extractApiErrorMessage, toastApiError } from '@/lib/api-error'
import { formatRelativeTime } from '@/lib/format'
import type { Site } from '@/types'

interface Props {
  site: Site
  isProduction: boolean
  /** The sheet that turns maintenance on or changes its message. */
  open: boolean
}

const props = defineProps<Props>()
const emit = defineEmits<{ 'update:open': [value: boolean]; updated: [site: Site] }>()

const POLL_MS = 2000
const DEFAULT_MESSAGE = 'We are making some changes and will be back soon.'

const message = ref('')
const isSaving = ref(false)
const error = ref<string | null>(null)
let timer: ReturnType<typeof setTimeout> | undefined

const maintenance = computed(() => props.site.maintenance)
const canManage = computed(() => props.site.can?.deploy === true)

async function change(enabled: boolean): Promise<void> {
  isSaving.value = true
  error.value = null

  try {
    const updated = await updateSiteMaintenance(props.site.id, {
      enabled,
      ...(enabled ? { message: message.value.trim() || DEFAULT_MESSAGE } : {}),
    })
    emit('updated', updated)
    emit('update:open', false)
  } catch (exception) {
    if (enabled) {
      error.value = extractApiErrorMessage(exception, 'Unable to turn on maintenance mode.')
    } else {
      toastApiError('Unable to turn off maintenance mode.', exception)
    }
  } finally {
    isSaving.value = false
  }
}

async function poll(): Promise<void> {
  const wasEnabled = maintenance.value?.enabled

  try {
    const site = await fetchSite(props.site.id)

    if (site.maintenance?.pending == null) {
      emit('updated', site)

      if (site.maintenance?.error) {
        toast.error('Maintenance mode was not changed.', { description: site.maintenance.error, duration: 10000 })
      } else if (site.maintenance?.enabled !== wasEnabled) {
        toast.success(site.maintenance?.enabled ? `${site.domain} is in maintenance mode.` : `${site.domain} is open again.`)
      }

      return
    }
  } catch {
    // Ask again: the change goes on without this page.
  }

  timer = setTimeout(() => void poll(), POLL_MS)
}

async function copyPreviewLink(): Promise<void> {
  try {
    await navigator.clipboard.writeText(maintenance.value?.previewUrl ?? '')
    toast.success('Preview link copied.')
  } catch (exception) {
    toastApiError('Unable to copy the link.', exception)
  }
}

watch(() => [props.site.id, maintenance.value?.pending], () => {
  clearTimeout(timer)

  if (maintenance.value?.pending) {
    timer = setTimeout(() => void poll(), POLL_MS)
  }
}, { immediate: true })

watch(() => props.open, (isOpen) => {
  if (isOpen) {
    message.value = maintenance.value?.message ?? DEFAULT_MESSAGE
    error.value = null
  }
}, { immediate: true })

onUnmounted(() => clearTimeout(timer))
</script>

<template>
  <div>
    <section
      v-if="maintenance && (maintenance.enabled || maintenance.pending || maintenance.error)"
      class="flex flex-col gap-4 rounded-lg border border-yellow-500/40 bg-yellow-500/5 p-4 text-sm sm:flex-row sm:items-start sm:justify-between"
      role="status"
      data-testid="maintenance-banner"
    >
      <div class="flex min-w-0 gap-3">
        <ConstructionIcon class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
        <div class="min-w-0 space-y-1">
          <p class="font-semibold">
            <template v-if="maintenance.pending">
              {{ maintenance.pending === 'on' ? 'Applying maintenance mode…' : 'Reopening the site…' }}
            </template>
            <template v-else-if="maintenance.enabled">
              Maintenance mode is on<template v-if="maintenance.startedAt">
                since {{ formatRelativeTime(maintenance.startedAt) }}
              </template>
            </template>
            <template v-else>
              Maintenance mode was not turned on. The site is open.
            </template>
          </p>
          <p v-if="maintenance.error" class="whitespace-pre-wrap break-words text-destructive">
            {{ maintenance.error }}
          </p>
          <p v-if="maintenance.enabled" class="break-words text-muted-foreground">
            Visitors see: “{{ maintenance.message }}” Queue workers and cron jobs keep running.
          </p>
        </div>
      </div>
      <div v-if="canManage && !maintenance.pending" class="flex shrink-0 flex-wrap gap-2">
        <template v-if="maintenance.enabled">
          <Button v-if="maintenance.previewUrl" size="sm" variant="outline" as-child>
            <a :href="maintenance.previewUrl" target="_blank" rel="noopener noreferrer">Preview site</a>
          </Button>
          <Button v-if="maintenance.previewUrl" type="button" size="sm" variant="outline" @click="copyPreviewLink">
            Copy preview link
          </Button>
          <Button type="button" size="sm" variant="outline" @click="emit('update:open', true)">
            Change message
          </Button>
          <Button type="button" size="sm" :disabled="isSaving" data-testid="maintenance-off" @click="change(false)">
            Turn off
          </Button>
        </template>
        <Button v-else type="button" size="sm" variant="outline" @click="emit('update:open', true)">
          Try again
        </Button>
      </div>
    </section>

    <Sheet :open="open" @update:open="(value) => emit('update:open', value)">
      <SheetContent side="right" class="flex w-full flex-col sm:max-w-md">
        <SheetHeader>
          <SheetTitle>{{ maintenance?.enabled ? 'Change message' : 'Turn on maintenance mode' }}</SheetTitle>
          <SheetDescription>
            Every visitor of {{ site.domain }} and its other domains gets a notice instead of the site.
          </SheetDescription>
        </SheetHeader>
        <SheetBody>
          <form id="maintenance-form" class="space-y-4" @submit.prevent="change(true)">
            <ProductionWarningBanner
              v-if="isProduction && !maintenance?.enabled"
              :resource-name="site.domain"
              :is-production="true"
              variant="inline"
              message="This takes a production site offline for visitors."
            />
            <p v-if="error !== null" class="text-sm text-destructive" role="alert" data-testid="maintenance-error">
              {{ error }}
            </p>
            <div class="space-y-2">
              <Label for="maintenance-message">Message for visitors</Label>
              <Textarea id="maintenance-message" v-model="message" rows="4" maxlength="300" />
            </div>
            <ul class="list-disc space-y-1 pl-5 text-sm text-muted-foreground">
              <li>You get a preview link to check the real site before reopening it.</li>
              <li>Deploys, health checks and certificate renewals still work.</li>
              <li>Calls from other services, such as payment webhooks, are refused with status 503.</li>
              <li>Queue workers and cron jobs keep running.</li>
            </ul>
          </form>
        </SheetBody>
        <SheetFooter>
          <Button type="button" variant="outline" @click="emit('update:open', false)">
            Cancel
          </Button>
          <Button type="submit" form="maintenance-form" :disabled="isSaving" data-testid="maintenance-submit">
            {{ maintenance?.enabled ? 'Save message' : 'Turn on' }}
          </Button>
        </SheetFooter>
      </SheetContent>
    </Sheet>
  </div>
</template>
