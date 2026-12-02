<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { toast } from 'vue-sonner'
import { KeyRoundIcon } from '@lucide/vue'
import ConfirmDestructiveDialog from '@/components/common/ConfirmDestructiveDialog.vue'
import EmptyState from '@/components/common/EmptyState.vue'
import LoadErrorPanel from '@/components/common/LoadErrorPanel.vue'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { useCredentialReveal } from '@/composables/useCredentialReveal'
import { fetchDatabaseUsers, removeDatabaseUser, revealDatabasePassword } from '@/features/databases/managementApi'
import type { DatabaseUserRecord } from '@/features/databases/managementTypes'
import type { DatabaseEngine } from '@/features/databases/types'
import { describeApiError, toastApiError } from '@/lib/api-error'

interface Props {
  serverId: string
  engine: DatabaseEngine
  canManage: boolean
  /** Changes when finished work may have altered the list. */
  refreshKey: number
}

const props = defineProps<Props>()
const emit = defineEmits<{ add: []; queued: [] }>()

const users = ref<DatabaseUserRecord[]>([])
const isLoading = ref(true)
const loadError = ref<string | null>(null)
const removing = ref<DatabaseUserRecord | null>(null)
const { revealedValues, isPending, hide, setRevealed, markPending, clearPending } = useCredentialReveal()

const visibleUsers = computed(() => users.value.filter(user => user.engine === props.engine))

async function load(): Promise<void> {
  loadError.value = null

  try {
    users.value = await fetchDatabaseUsers(props.serverId)
  } catch (error) {
    loadError.value = describeApiError(error, 'Unable to load database users.')
  } finally {
    isLoading.value = false
  }
}

async function toggleReveal(user: DatabaseUserRecord): Promise<void> {
  if (revealedValues.value[user.id] !== undefined) {
    hide(user.id)

    return
  }

  markPending(user.id)

  try {
    setRevealed(user.id, await revealDatabasePassword(user.id))
  } catch (error) {
    toastApiError('Unable to show the password.', error)
  } finally {
    clearPending(user.id)
  }
}

async function remove(): Promise<void> {
  const user = removing.value
  removing.value = null

  if (user === null) {
    return
  }

  try {
    await removeDatabaseUser(user.id)
    toast.success(`Removing ${user.username}.`)
    emit('queued')
  } catch (error) {
    toastApiError('Unable to remove the user.', error)
  }
}

watch(() => [props.serverId, props.refreshKey], () => void load(), { immediate: true })
</script>

<template>
  <div class="space-y-4">
    <Skeleton v-if="isLoading" class="h-24 w-full rounded-lg" />
    <LoadErrorPanel v-else-if="loadError !== null" :message="loadError" @retry="load()" />

    <EmptyState
      v-else-if="visibleUsers.length === 0"
      :icon="KeyRoundIcon"
      title="No users created here yet"
      description="Users made outside HelixDeploy are not listed."
      @action="emit('add')"
    >
      <template v-if="canManage" #default>
        Add user
      </template>
    </EmptyState>

    <template v-else>
      <div v-if="canManage" class="flex justify-end">
        <Button type="button" variant="outline" size="sm" @click="emit('add')">
          Add user
        </Button>
      </div>
      <ul class="panel divide-y" data-testid="database-users">
        <li v-for="user in visibleUsers" :key="user.id" class="flex flex-col gap-3 p-4 sm:flex-row sm:items-center sm:justify-between">
          <div class="min-w-0">
            <p class="truncate font-mono text-sm font-medium">
              {{ user.username }}
            </p>
            <p class="text-sm text-muted-foreground">
              Access to <span class="font-mono">{{ user.database }}</span>
            </p>
            <p v-if="revealedValues[user.id] !== undefined" class="mt-1 break-all font-mono text-sm">
              {{ revealedValues[user.id] }}
            </p>
          </div>
          <div v-if="canManage" class="flex shrink-0 gap-2">
            <Button type="button" size="sm" variant="outline" :disabled="isPending(user.id)" @click="toggleReveal(user)">
              {{ revealedValues[user.id] === undefined ? 'Show password' : 'Hide password' }}
            </Button>
            <Button type="button" size="sm" variant="ghost" :aria-label="`Remove ${user.username}`" @click="removing = user">
              Remove
            </Button>
          </div>
        </li>
      </ul>
    </template>

    <ConfirmDestructiveDialog
      v-if="removing !== null"
      :open="true"
      title="Remove database user"
      :description="`Anything that signs in as ${removing.username} will stop working. The data in ${removing.database} stays.`"
      :confirm-text="removing.username"
      confirm-button-label="Remove user"
      @update:open="(value) => { if (!value) removing = null }"
      @confirm="remove"
    />
  </div>
</template>
