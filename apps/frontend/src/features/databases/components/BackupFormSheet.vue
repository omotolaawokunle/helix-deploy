<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { toast } from 'vue-sonner'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import DatabaseFormSheet from '@/features/databases/components/DatabaseFormSheet.vue'
import { createBackupSchedule, startBackup, updateBackupSchedule } from '@/features/databases/managementApi'
import { DATABASE_ENGINE_LABELS, type BackupDestination, type BackupSchedule } from '@/features/databases/managementTypes'
import type { DatabaseEngine } from '@/features/databases/types'
import { extractApiErrorMessage } from '@/lib/api-error'

interface Props {
  open: boolean
  serverId: string
  engine: DatabaseEngine
  /** Back up once, or on a schedule. */
  kind: 'once' | 'schedule'
  schedule: BackupSchedule | null
  destinations: BackupDestination[]
  databases: string[]
  /** The database that is open, as a first choice. */
  database?: string | null
}

const props = defineProps<Props>()
const emit = defineEmits<{ 'update:open': [value: boolean]; saved: [] }>()

const PRESETS = [
  { value: '0 3 * * *', label: 'Every day at 03:00 UTC' },
  { value: '0 */6 * * *', label: 'Every 6 hours' },
  { value: '0 * * * *', label: 'Every hour' },
  { value: '0 3 * * 0', label: 'Every Sunday at 03:00 UTC' },
]

const database = ref('')
const destinationId = ref('')
const preset = ref(PRESETS[0].value)
const customCron = ref('')
const keepLast = ref(14)
const enabled = ref(true)
const isSubmitting = ref(false)
const error = ref<string | null>(null)

const cronExpression = computed(() => (preset.value === 'custom' ? customCron.value.trim() : preset.value))
const canSubmit = computed(() => database.value.trim() !== ''
  && destinationId.value !== ''
  && (props.kind === 'once' || (cronExpression.value !== '' && keepLast.value >= 1 && keepLast.value <= 365)))

watch(() => props.open, (isOpen) => {
  if (!isOpen) {
    return
  }

  const schedule = props.schedule
  const isPreset = schedule === null || PRESETS.some(option => option.value === schedule.cronExpression)
  database.value = schedule?.database ?? props.database ?? ''
  destinationId.value = schedule?.destinationId ?? props.destinations[0]?.id ?? ''
  preset.value = isPreset ? schedule?.cronExpression ?? PRESETS[0].value : 'custom'
  customCron.value = isPreset ? '' : schedule?.cronExpression ?? ''
  keepLast.value = schedule?.keepLast ?? 14
  enabled.value = schedule?.enabled ?? true
  error.value = null
}, { immediate: true })

async function submit(): Promise<void> {
  isSubmitting.value = true
  error.value = null
  const target = {
    engine: props.schedule?.engine ?? props.engine,
    database: database.value.trim(),
    destinationId: destinationId.value,
  }

  try {
    if (props.kind === 'once') {
      await startBackup(props.serverId, target)
      toast.success('Backup started.')
    } else {
      const payload = { ...target, cronExpression: cronExpression.value, keepLast: keepLast.value, enabled: enabled.value }
      await (props.schedule === null
        ? createBackupSchedule(props.serverId, payload)
        : updateBackupSchedule(props.schedule.id, payload))
      toast.success('Backup schedule saved.')
    }

    emit('update:open', false)
    emit('saved')
  } catch (exception) {
    error.value = extractApiErrorMessage(exception, 'Unable to save.')
  } finally {
    isSubmitting.value = false
  }
}
</script>

<template>
  <DatabaseFormSheet
    :open="open"
    :title="kind === 'once' ? 'Back up now' : schedule === null ? 'Schedule backups' : 'Edit backup schedule'"
    :description="`${DATABASE_ENGINE_LABELS[schedule?.engine ?? engine]} on this server.`"
    :submit-label="kind === 'once' ? 'Back up now' : 'Save schedule'"
    :can-submit="canSubmit"
    :is-submitting="isSubmitting"
    :error="error"
    @update:open="(value) => emit('update:open', value)"
    @submit="submit"
  >
    <div class="space-y-2">
      <Label for="backup-database">Database</Label>
      <Input id="backup-database" v-model="database" class="font-mono" list="backup-databases" autocomplete="off" spellcheck="false" />
      <datalist id="backup-databases">
        <option v-for="name in databases" :key="name" :value="name" />
      </datalist>
    </div>

    <div class="space-y-2">
      <Label for="backup-destination">Storage</Label>
      <Select v-model="destinationId">
        <SelectTrigger id="backup-destination">
          <SelectValue placeholder="Choose storage" />
        </SelectTrigger>
        <SelectContent>
          <SelectItem v-for="destination in destinations" :key="destination.id" :value="destination.id">
            {{ destination.name }} ({{ destination.bucket }})
          </SelectItem>
        </SelectContent>
      </Select>
    </div>

    <template v-if="kind === 'schedule'">
      <div class="space-y-2">
        <Label for="backup-frequency">How often</Label>
        <Select v-model="preset">
          <SelectTrigger id="backup-frequency">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            <SelectItem v-for="option in PRESETS" :key="option.value" :value="option.value">
              {{ option.label }}
            </SelectItem>
            <SelectItem value="custom">
              Custom
            </SelectItem>
          </SelectContent>
        </Select>
      </div>
      <div v-if="preset === 'custom'" class="space-y-2">
        <Label for="backup-cron">Cron expression (UTC)</Label>
        <Input id="backup-cron" v-model="customCron" class="font-mono" placeholder="30 2 * * 1-5" />
        <p class="text-sm text-muted-foreground">
          At most once an hour.
        </p>
      </div>
      <div class="space-y-2">
        <Label for="backup-keep">Backups to keep</Label>
        <Input id="backup-keep" v-model.number="keepLast" type="number" min="1" max="365" />
        <p class="text-sm text-muted-foreground">
          Older ones from this schedule are deleted after the next successful backup.
        </p>
      </div>
      <div class="flex items-center gap-3">
        <input id="backup-enabled" v-model="enabled" type="checkbox" class="rounded border-input">
        <Label for="backup-enabled">Schedule is on</Label>
      </div>
    </template>
  </DatabaseFormSheet>
</template>
