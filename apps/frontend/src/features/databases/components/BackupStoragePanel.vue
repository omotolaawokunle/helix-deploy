<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { toast } from 'vue-sonner'
import ConfirmDestructiveDialog from '@/components/common/ConfirmDestructiveDialog.vue'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Skeleton } from '@/components/ui/skeleton'
import DatabaseFormSheet from '@/features/databases/components/DatabaseFormSheet.vue'
import { createBackupDestination, deleteBackupDestination, fetchBackupDestinations } from '@/features/databases/managementApi'
import type { BackupDestination } from '@/features/databases/managementTypes'
import { describeApiError, extractApiErrorMessage, toastApiError } from '@/lib/api-error'

interface Props {
  organizationId: string
  canManage: boolean
}

const props = defineProps<Props>()

const destinations = ref<BackupDestination[]>([])
const isLoading = ref(true)
const loadError = ref<string | null>(null)
const deleting = ref<BackupDestination | null>(null)
const isOpen = ref(false)
const isSubmitting = ref(false)
const formError = ref<string | null>(null)

const emptyForm = { name: '', endpoint: '', region: '', bucket: '', prefix: '', accessKeyId: '', secretAccessKey: '' }
const form = ref({ ...emptyForm })

const canSubmit = computed(() => [
  form.value.name,
  form.value.region,
  form.value.bucket,
  form.value.accessKeyId,
  form.value.secretAccessKey,
].every(value => value.trim() !== ''))

async function load(): Promise<void> {
  loadError.value = null

  try {
    destinations.value = await fetchBackupDestinations(props.organizationId)
  } catch (error) {
    loadError.value = describeApiError(error, 'Unable to load backup storage.')
  } finally {
    isLoading.value = false
  }
}

function openForm(): void {
  form.value = { ...emptyForm }
  formError.value = null
  isOpen.value = true
}

async function submit(): Promise<void> {
  isSubmitting.value = true
  formError.value = null

  try {
    const created = await createBackupDestination(props.organizationId, {
      name: form.value.name.trim(),
      endpoint: form.value.endpoint.trim() || null,
      region: form.value.region.trim(),
      bucket: form.value.bucket.trim(),
      prefix: form.value.prefix.trim() || null,
      accessKeyId: form.value.accessKeyId.trim(),
      secretAccessKey: form.value.secretAccessKey.trim(),
    })
    destinations.value = [...destinations.value, created]
    isOpen.value = false
    form.value = { ...emptyForm }
    toast.success('Backup storage connected.')
  } catch (error) {
    formError.value = extractApiErrorMessage(error, 'Unable to connect the storage.')
  } finally {
    isSubmitting.value = false
  }
}

async function confirmDelete(): Promise<void> {
  const destination = deleting.value
  deleting.value = null

  if (destination === null) {
    return
  }

  try {
    await deleteBackupDestination(destination.id)
    destinations.value = destinations.value.filter(entry => entry.id !== destination.id)
    toast.success('Backup storage removed.')
  } catch (error) {
    toastApiError('Unable to remove the storage.', error)
  }
}

watch(() => props.organizationId, () => void load(), { immediate: true })
</script>

<template>
  <section class="panel space-y-4 p-6" data-testid="backup-storage-panel">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
      <div class="space-y-1">
        <h2 class="section-label">
          Backup storage
        </h2>
        <p class="text-sm text-muted-foreground">
          S3-compatible buckets for database backups: AWS, Cloudflare R2, DigitalOcean Spaces, Backblaze B2 and others.
        </p>
      </div>
      <Button v-if="canManage" type="button" size="sm" variant="outline" data-testid="add-backup-storage" @click="openForm">
        Add storage
      </Button>
    </div>

    <Skeleton v-if="isLoading" class="h-12 w-full" />
    <p v-else-if="loadError !== null" class="text-sm text-destructive">
      {{ loadError }}
    </p>
    <p v-else-if="destinations.length === 0" class="text-sm text-muted-foreground">
      No storage connected.
    </p>
    <ul v-else class="divide-y rounded-lg border">
      <li v-for="destination in destinations" :key="destination.id" class="flex items-center justify-between gap-4 p-4 text-sm">
        <div class="min-w-0">
          <p class="truncate font-medium">
            {{ destination.name }}
          </p>
          <p class="truncate font-mono text-xs text-muted-foreground">
            {{ destination.bucket }}{{ destination.prefix ? `/${destination.prefix}` : '' }} · {{ destination.endpoint ?? `AWS ${destination.region}` }}
          </p>
        </div>
        <Button v-if="canManage" type="button" size="sm" variant="ghost" :aria-label="`Remove ${destination.name}`" @click="deleting = destination">
          Remove
        </Button>
      </li>
    </ul>

    <DatabaseFormSheet
      v-model:open="isOpen"
      title="Add backup storage"
      description="HelixDeploy writes and deletes a small test file before saving. Keys are encrypted, never shown again, and never sent to your servers."
      :submit-label="isSubmitting ? 'Checking…' : 'Connect storage'"
      :can-submit="canSubmit"
      :is-submitting="isSubmitting"
      :error="formError"
      @submit="submit"
    >
      <div class="space-y-2">
        <Label for="storage-name">Name</Label>
        <Input id="storage-name" v-model="form.name" placeholder="Offsite backups" />
      </div>
      <div class="space-y-2">
        <Label for="storage-endpoint">Endpoint</Label>
        <Input id="storage-endpoint" v-model="form.endpoint" placeholder="https://fra1.digitaloceanspaces.com" autocomplete="off" />
        <p class="text-sm text-muted-foreground">
          Leave empty for AWS. Must use https.
        </p>
      </div>
      <div class="grid gap-4 sm:grid-cols-2">
        <div class="space-y-2">
          <Label for="storage-region">Region</Label>
          <Input id="storage-region" v-model="form.region" placeholder="eu-central-1 or auto" autocomplete="off" />
        </div>
        <div class="space-y-2">
          <Label for="storage-bucket">Bucket</Label>
          <Input id="storage-bucket" v-model="form.bucket" autocomplete="off" />
        </div>
      </div>
      <div class="space-y-2">
        <Label for="storage-prefix">Folder (optional)</Label>
        <Input id="storage-prefix" v-model="form.prefix" placeholder="helix/production" autocomplete="off" />
      </div>
      <div class="space-y-2">
        <Label for="storage-key">Access key ID</Label>
        <Input id="storage-key" v-model="form.accessKeyId" autocomplete="off" />
      </div>
      <div class="space-y-2">
        <Label for="storage-secret">Secret access key</Label>
        <Input id="storage-secret" v-model="form.secretAccessKey" type="password" autocomplete="new-password" />
        <p class="text-sm text-muted-foreground">
          Needs permission to read, write and delete in this bucket only.
        </p>
      </div>
    </DatabaseFormSheet>

    <ConfirmDestructiveDialog
      v-if="deleting !== null"
      :open="true"
      title="Remove backup storage"
      description="HelixDeploy forgets this storage and the backups in it, so they can no longer be restored here. The files stay in the bucket."
      :confirm-text="deleting.name"
      confirm-button-label="Remove storage"
      @update:open="(value) => { if (!value) deleting = null }"
      @confirm="confirmDelete"
    />
  </section>
</template>
