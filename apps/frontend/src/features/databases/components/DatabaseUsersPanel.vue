<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { toast } from 'vue-sonner'
import ConfirmDestructiveDialog from '@/components/common/ConfirmDestructiveDialog.vue'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { useCredentialReveal } from '@/composables/useCredentialReveal'
import DatabasePane from '@/features/databases/components/DatabasePane.vue'
import DatabasePaneMessage from '@/features/databases/components/DatabasePaneMessage.vue'
import { fetchDatabaseUsers, removeDatabaseUser, revealDatabasePassword } from '@/features/databases/managementApi'
import type { DatabaseUserRecord } from '@/features/databases/managementTypes'
import type { DatabaseEngine } from '@/features/databases/types'
import { describeApiError, toastApiError } from '@/lib/api-error'

interface Props {
  serverId: string
  engine: DatabaseEngine
  /** Only users of this database, or everyone when null. */
  database: string | null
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

const visibleUsers = computed(() => users.value
  .filter(user => user.engine === props.engine && (props.database === null || user.database === props.database)))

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
  <DatabasePane :title="database === null ? 'Users' : `Users of ${database}`">
    <template #detail>
      Users made outside HelixDeploy are not listed.
    </template>
    <template v-if="canManage" #actions>
      <Button type="button" size="sm" data-testid="add-database-user" @click="emit('add')">
        Add user
      </Button>
    </template>

    <div v-if="isLoading" class="space-y-5 p-4" role="status">
      <span class="sr-only">Loading users</span>
      <Skeleton v-for="width in ['w-48', 'w-36', 'w-40']" :key="width" class="h-5" :class="width" />
    </div>
    <DatabasePaneMessage v-else-if="loadError !== null" title="Unable to load the users" :description="loadError" action-label="Try again" is-error @action="load()" />
    <DatabasePaneMessage
      v-else-if="visibleUsers.length === 0"
      title="No users yet"
      description="Give each app its own user. It gets a generated password and can only reach its own database."
    />
    <ul v-else class="divide-y" data-testid="database-users">
      <li v-for="user in visibleUsers" :key="user.id" class="flex flex-col gap-2 px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
        <div class="min-w-0">
          <p class="truncate font-mono text-sm font-medium" :title="user.username">
            {{ user.username }}
          </p>
          <p v-if="database === null" class="truncate text-sm text-muted-foreground">
            Access to <span class="font-mono">{{ user.database }}</span>
          </p>
          <p v-if="revealedValues[user.id] !== undefined" class="mt-1 select-all break-all font-mono text-sm">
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
  </DatabasePane>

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
</template>
