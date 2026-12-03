<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { toast } from 'vue-sonner'
import ConfirmDestructiveDialog from '@/components/common/ConfirmDestructiveDialog.vue'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { useActiveOrg } from '@/composables/useActiveOrg'
import BackupFormSheet from '@/features/databases/components/BackupFormSheet.vue'
import DatabasePane from '@/features/databases/components/DatabasePane.vue'
import DatabasePaneMessage from '@/features/databases/components/DatabasePaneMessage.vue'
import DatabaseTaskStatusBadge from '@/features/databases/components/DatabaseTaskStatusBadge.vue'
import RestoreBackupSheet from '@/features/databases/components/RestoreBackupSheet.vue'
import {
  deleteBackup,
  deleteBackupSchedule,
  fetchBackupDestinations,
  fetchBackupSchedules,
  fetchOrganizationBackups,
} from '@/features/databases/managementApi'
import {
  formatBytes,
  isActiveTask,
  type BackupDestination,
  type BackupSchedule,
  type DatabaseBackup,
} from '@/features/databases/managementTypes'
import type { DatabaseEngine } from '@/features/databases/types'
import { describeApiError, toastApiError } from '@/lib/api-error'
import { formatRelativeTime } from '@/lib/format'

interface Props {
  serverId: string
  engine: DatabaseEngine
  /** Only backups of this database, or all of them when null. */
  database: string | null
  canManage: boolean
  isProduction: boolean
  databases: string[]
  backups: DatabaseBackup[]
}

const props = defineProps<Props>()
const emit = defineEmits<{ changed: [] }>()

const { orgId } = useActiveOrg()
const destinations = ref<BackupDestination[]>([])
const schedules = ref<BackupSchedule[]>([])
const otherBackups = ref<DatabaseBackup[]>([])
const showAllServers = ref(false)
const isLoading = ref(true)
const loadError = ref<string | null>(null)

const formKind = ref<'once' | 'schedule'>('once')
const isFormOpen = ref(false)
const editingSchedule = ref<BackupSchedule | null>(null)
const restoring = ref<DatabaseBackup | null>(null)
const deletingBackup = ref<DatabaseBackup | null>(null)
const deletingSchedule = ref<BackupSchedule | null>(null)

const visibleSchedules = computed(() => schedules.value
  .filter(schedule => schedule.engine === props.engine && isShown(schedule.database)))
const visibleBackups = computed(() => (showAllServers.value ? otherBackups.value : props.backups)
  .filter(backup => backup.engine === props.engine && (showAllServers.value || isShown(backup.database))))

function isShown(database: string): boolean {
  return props.database === null || database === props.database
}

async function load(): Promise<void> {
  if (orgId.value === null) {
    return
  }

  loadError.value = null

  try {
    [destinations.value, schedules.value] = await Promise.all([
      fetchBackupDestinations(orgId.value),
      fetchBackupSchedules(props.serverId),
    ])
  } catch (error) {
    loadError.value = describeApiError(error, 'Unable to load backup settings.')
  } finally {
    isLoading.value = false
  }
}

async function toggleAllServers(): Promise<void> {
  if (showAllServers.value || orgId.value === null) {
    showAllServers.value = false

    return
  }

  try {
    otherBackups.value = await fetchOrganizationBackups(orgId.value)
    showAllServers.value = true
  } catch (error) {
    toastApiError('Unable to load backups from other servers.', error)
  }
}

function openForm(kind: 'once' | 'schedule', schedule: BackupSchedule | null = null): void {
  formKind.value = kind
  editingSchedule.value = schedule
  isFormOpen.value = true
}

function handleSaved(): void {
  void load()
  emit('changed')
}

async function confirmDeleteBackup(): Promise<void> {
  const backup = deletingBackup.value
  deletingBackup.value = null

  if (backup === null) {
    return
  }

  try {
    await deleteBackup(backup.id)
    otherBackups.value = otherBackups.value.filter(entry => entry.id !== backup.id)
    toast.success('Backup deleted.')
    emit('changed')
  } catch (error) {
    toastApiError('Unable to delete the backup.', error)
  }
}

async function confirmDeleteSchedule(): Promise<void> {
  const schedule = deletingSchedule.value
  deletingSchedule.value = null

  if (schedule === null) {
    return
  }

  try {
    await deleteBackupSchedule(schedule.id)
    schedules.value = schedules.value.filter(entry => entry.id !== schedule.id)
    toast.success('Backup schedule deleted.')
  } catch (error) {
    toastApiError('Unable to delete the schedule.', error)
  }
}

watch(() => [props.serverId, orgId.value], () => void load(), { immediate: true })
</script>

<template>
  <DatabasePane :title="database === null ? 'Backups' : `Backups of ${database}`">
    <template #detail>
      <template v-if="destinations.length > 0">
        Stored in {{ destinations.map(destination => destination.name).join(', ') }}
      </template>
    </template>
    <template v-if="canManage && destinations.length > 0" #actions>
      <Button type="button" size="sm" variant="outline" data-testid="add-schedule" @click="openForm('schedule')">
        Schedule backups
      </Button>
      <Button type="button" size="sm" data-testid="backup-now" @click="openForm('once')">
        Back up now
      </Button>
    </template>

    <div v-if="isLoading" class="space-y-5 p-4" role="status">
      <span class="sr-only">Loading backups</span>
      <Skeleton v-for="width in ['w-48', 'w-64', 'w-40']" :key="width" class="h-5" :class="width" />
    </div>
    <DatabasePaneMessage v-else-if="loadError !== null" title="Unable to load the backups" :description="loadError" action-label="Try again" is-error @action="load()" />
    <DatabasePaneMessage
      v-else-if="destinations.length === 0"
      title="Connect storage first"
      :description="`Backups go to an S3-compatible bucket, so they survive losing this server.${canManage ? '' : ' Ask an owner or admin to add one.'}`"
      data-testid="no-backup-storage"
    >
      <Button v-if="canManage" as-child size="sm" class="mt-4">
        <RouterLink to="/settings/integrations">
          Add backup storage
        </RouterLink>
      </Button>
    </DatabasePaneMessage>

    <template v-else>
      <section>
        <h3 class="px-4 pb-2 pt-4 text-sm font-medium">
          Schedules
        </h3>
        <p v-if="visibleSchedules.length === 0" class="px-4 pb-2 text-sm text-muted-foreground">
          {{ database === null ? 'No database here is backed up automatically.' : 'This database is not backed up automatically.' }}
        </p>
        <ul v-else class="divide-y border-y" data-testid="backup-schedules">
          <li v-for="schedule in visibleSchedules" :key="schedule.id" class="flex flex-col gap-3 px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="min-w-0 text-sm">
              <p class="flex items-center gap-2">
                <span class="truncate font-mono font-medium">{{ schedule.database }}</span>
                <Badge v-if="!schedule.enabled" variant="outline">
                  Off
                </Badge>
              </p>
              <p class="text-muted-foreground">
                <span class="font-mono">{{ schedule.cronExpression }}</span> UTC to {{ schedule.destinationName }}, keeps {{ schedule.keepLast }}<template v-if="schedule.nextRunAt">. Next {{ formatRelativeTime(schedule.nextRunAt) }}</template>
              </p>
            </div>
            <div v-if="canManage" class="flex shrink-0 gap-2">
              <Button type="button" size="sm" variant="outline" :aria-label="`Edit schedule for ${schedule.database}`" @click="openForm('schedule', schedule)">
                Edit
              </Button>
              <Button type="button" size="sm" variant="ghost" :aria-label="`Delete schedule for ${schedule.database}`" @click="deletingSchedule = schedule">
                Delete
              </Button>
            </div>
          </li>
        </ul>
      </section>

      <section>
        <div class="flex flex-wrap items-center justify-between gap-2 px-4 pb-2 pt-5">
          <h3 class="text-sm font-medium">
            {{ showAllServers ? 'Backups from all servers' : 'Backups' }}
          </h3>
          <Button v-if="canManage" type="button" size="sm" variant="ghost" data-testid="toggle-all-servers" @click="toggleAllServers">
            {{ showAllServers ? 'Show this server only' : 'Show all servers' }}
          </Button>
        </div>
        <p v-if="visibleBackups.length === 0" class="px-4 pb-4 text-sm text-muted-foreground">
          No backups yet. Back up now, or set a schedule.
        </p>
        <ul v-else class="divide-y border-y" data-testid="database-backups">
          <li v-for="backup in visibleBackups" :key="backup.id" class="flex flex-col gap-3 px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="min-w-0 text-sm">
              <p class="flex items-center gap-2">
                <DatabaseTaskStatusBadge :status="backup.status" />
                <span class="truncate font-mono font-medium">{{ backup.database }}</span>
              </p>
              <p class="mt-1 text-muted-foreground">
                <template v-if="showAllServers">
                  {{ backup.serverName }} ·
                </template>
                {{ formatRelativeTime(backup.createdAt) }}<template v-if="backup.sizeBytes !== null"> · {{ formatBytes(backup.sizeBytes) }}</template> · {{ backup.scheduled ? 'Scheduled' : 'Manual' }} · {{ backup.destinationName }}
              </p>
              <p v-if="backup.error" class="mt-1 whitespace-pre-wrap break-words text-destructive">
                {{ backup.error }}
              </p>
            </div>
            <div v-if="canManage && !isActiveTask(backup)" class="flex shrink-0 gap-2">
              <Button
                v-if="backup.status === 'succeeded'"
                type="button"
                size="sm"
                variant="outline"
                data-testid="restore-backup"
                :aria-label="`Restore ${backup.database}`"
                @click="restoring = backup"
              >
                Restore
              </Button>
              <Button type="button" size="sm" variant="ghost" :aria-label="`Delete backup of ${backup.database}`" @click="deletingBackup = backup">
                Delete
              </Button>
            </div>
          </li>
        </ul>
      </section>
    </template>
  </DatabasePane>

  <BackupFormSheet
    v-model:open="isFormOpen"
    :server-id="serverId"
    :engine="engine"
    :kind="formKind"
    :schedule="editingSchedule"
    :destinations="destinations"
    :databases="databases"
    :database="database"
    @saved="handleSaved"
  />
  <RestoreBackupSheet
    :open="restoring !== null"
    :server-id="serverId"
    :backup="restoring"
    :is-production="isProduction"
    @update:open="(value) => { if (!value) restoring = null }"
    @queued="emit('changed')"
  />
  <ConfirmDestructiveDialog
    v-if="deletingBackup !== null"
    :open="true"
    title="Delete backup"
    description="The file is deleted from storage. This cannot be undone."
    :confirm-text="deletingBackup.database"
    confirm-button-label="Delete backup"
    @update:open="(value) => { if (!value) deletingBackup = null }"
    @confirm="confirmDeleteBackup"
  />
  <ConfirmDestructiveDialog
    v-if="deletingSchedule !== null"
    :open="true"
    title="Delete backup schedule"
    :description="`${deletingSchedule.database} will no longer be backed up by this schedule. Its existing backups stay until you delete them.`"
    :confirm-text="deletingSchedule.database"
    confirm-button-label="Delete schedule"
    @update:open="(value) => { if (!value) deletingSchedule = null }"
    @confirm="confirmDeleteSchedule"
  />
</template>
