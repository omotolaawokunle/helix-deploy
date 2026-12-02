<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { toast } from 'vue-sonner'
import ProductionWarningBanner from '@/components/common/ProductionWarningBanner.vue'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import DatabaseFormSheet from '@/features/databases/components/DatabaseFormSheet.vue'
import { restoreBackup } from '@/features/databases/managementApi'
import type { DatabaseBackup } from '@/features/databases/managementTypes'
import { extractApiErrorMessage } from '@/lib/api-error'

interface Props {
  open: boolean
  serverId: string
  backup: DatabaseBackup | null
  isProduction: boolean
}

const props = defineProps<Props>()
const emit = defineEmits<{ 'update:open': [value: boolean]; queued: [] }>()

const mode = ref<'new' | 'replace'>('new')
const database = ref('')
const username = ref('')
const confirmation = ref('')
const isSubmitting = ref(false)
const error = ref<string | null>(null)

const canSubmit = computed(() => database.value.trim() !== ''
  && (mode.value === 'new' || confirmation.value === database.value.trim()))

watch(() => [props.open, mode.value] as const, ([isOpen], previous) => {
  if (!isOpen || props.backup === null) {
    return
  }

  if (previous?.[0] !== true) {
    mode.value = 'new'
  }

  const safeName = props.backup.database.toLowerCase().replace(/[^a-z0-9_]/g, '_')
  database.value = mode.value === 'new' ? `${safeName}_restored` : props.backup.database
  username.value = ''
  confirmation.value = ''
  error.value = null
})

async function submit(): Promise<void> {
  if (props.backup === null) {
    return
  }

  isSubmitting.value = true
  error.value = null

  try {
    await restoreBackup(props.serverId, {
      backupId: props.backup.id,
      mode: mode.value,
      database: database.value.trim(),
      ...(mode.value === 'new' && username.value.trim() !== '' ? { username: username.value.trim() } : {}),
    })
    toast.success('Restore started.')
    emit('update:open', false)
    emit('queued')
  } catch (exception) {
    error.value = extractApiErrorMessage(exception, 'Unable to start the restore.')
  } finally {
    isSubmitting.value = false
  }
}
</script>

<template>
  <DatabaseFormSheet
    :open="open"
    title="Restore backup"
    :description="backup === null ? '' : `${backup.database} from ${backup.serverName}, ${new Date(backup.createdAt).toLocaleString()}.`"
    :submit-label="mode === 'replace' ? 'Replace database' : 'Restore'"
    :can-submit="canSubmit"
    :is-submitting="isSubmitting"
    :error="error"
    :destructive="mode === 'replace'"
    @update:open="(value) => emit('update:open', value)"
    @submit="submit"
  >
    <fieldset class="space-y-3">
      <legend class="text-sm font-medium">
        Restore to
      </legend>
      <div class="flex items-start gap-3">
        <input id="restore-new" v-model="mode" type="radio" value="new" class="mt-0.5">
        <div>
          <Label for="restore-new">A new database</Label>
          <p class="mt-1 text-sm text-muted-foreground">
            Nothing existing changes. Check the data, then point the site at it.
          </p>
        </div>
      </div>
      <div class="flex items-start gap-3">
        <input id="restore-replace" v-model="mode" type="radio" value="replace" class="mt-0.5" data-testid="restore-replace">
        <div>
          <Label for="restore-replace">An existing database, replacing its data</Label>
          <p class="mt-1 text-sm text-muted-foreground">
            The current data is kept under another name on this server until you drop it.
          </p>
        </div>
      </div>
    </fieldset>

    <div class="space-y-2">
      <Label for="restore-database">{{ mode === 'new' ? 'New database name' : 'Database to replace' }}</Label>
      <Input id="restore-database" v-model="database" class="font-mono" autocomplete="off" spellcheck="false" />
    </div>

    <div v-if="mode === 'new'" class="space-y-2">
      <Label for="restore-username">New user (optional)</Label>
      <Input id="restore-username" v-model="username" class="font-mono" maxlength="32" autocomplete="off" spellcheck="false" />
      <p class="text-sm text-muted-foreground">
        Creates a user that owns the restored data.
      </p>
    </div>

    <template v-else>
      <ProductionWarningBanner
        v-if="isProduction"
        :resource-name="database"
        :is-production="true"
        variant="inline"
        message="This replaces data on a production server."
      />
      <p class="text-sm text-muted-foreground">
        Anything written since the backup will be missing from {{ database || 'the database' }}. Sites using it lose their connection or show errors while the data is replaced.
      </p>
      <div class="space-y-2">
        <Label for="restore-confirm">Type <span class="font-mono font-semibold">{{ database }}</span> to confirm</Label>
        <Input id="restore-confirm" v-model="confirmation" class="font-mono" autocomplete="off" data-testid="restore-confirm" />
      </div>
    </template>
  </DatabaseFormSheet>
</template>
