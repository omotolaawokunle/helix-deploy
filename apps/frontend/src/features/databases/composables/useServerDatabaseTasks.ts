import { computed, onUnmounted, ref, watch, type Ref } from 'vue'
import { fetchDatabaseOperations, fetchServerBackups } from '@/features/databases/managementApi'
import { isActiveTask, type DatabaseBackup, type DatabaseOperation } from '@/features/databases/managementTypes'

const POLL_MS = 5000

/**
 * Recent changes and backups on a server. Realtime events trigger `reload`; while
 * something is running it also polls, so progress shows without a websocket.
 */
export function useServerDatabaseTasks(serverId: Ref<string>, onSettled: () => void) {
  const operations = ref<DatabaseOperation[]>([])
  const backups = ref<DatabaseBackup[]>([])
  const hasLoaded = ref(false)
  const loadFailed = ref(false)
  let timer: ReturnType<typeof setTimeout> | undefined

  const isBusy = computed(() => [...operations.value, ...backups.value].some(isActiveTask))

  async function reload(): Promise<void> {
    clearTimeout(timer)
    const id = serverId.value
    const wasBusy = isBusy.value

    try {
      const [nextOperations, nextBackups] = await Promise.all([fetchDatabaseOperations(id), fetchServerBackups(id)])

      if (id !== serverId.value) {
        return
      }

      operations.value = nextOperations
      backups.value = nextBackups
      loadFailed.value = false
    } catch {
      loadFailed.value = true
    } finally {
      hasLoaded.value = true
    }

    if (wasBusy && !isBusy.value) {
      onSettled()
    }

    if (isBusy.value) {
      clearTimeout(timer)
      timer = setTimeout(() => void reload(), POLL_MS)
    }
  }

  watch(serverId, () => void reload(), { immediate: true })
  onUnmounted(() => clearTimeout(timer))

  return { operations, backups, hasLoaded, loadFailed, isBusy, reload }
}
