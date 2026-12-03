import { computed, onBeforeUnmount, ref, watch, type Ref } from 'vue'
import { fetchServerSslCertificates } from '@/features/servers/api'
import type { ServerSslOverview } from '@/features/servers/types'
import { describeApiError } from '@/lib/api-error'

const POLL_INTERVAL_MS = 5000
const MAX_POLL_ATTEMPTS = 12

export function useServerSslOverview(serverId: Ref<string>): {
  overview: Ref<ServerSslOverview | null>
  isLoading: Ref<boolean>
  isRefreshing: Ref<boolean>
  loadError: Ref<string | null>
  lastCheckedAt: Ref<string | null>
  hasSites: Ref<boolean>
  hasUnadoptedSites: Ref<boolean>
  isBackgroundUpdatePending: Ref<boolean>
  loadOverview: () => Promise<void>
  refreshOverview: () => Promise<void>
  beginBackgroundRefresh: () => void
} {
  const overview = ref<ServerSslOverview | null>(null)
  const isLoading = ref(true)
  const isRefreshing = ref(false)
  const loadError = ref<string | null>(null)
  const isBackgroundUpdatePending = ref(false)

  let pollTimer: ReturnType<typeof setInterval> | null = null
  let pollAttempts = 0

  const hasSites = computed(
    (): boolean => (overview.value?.certificates.length ?? 0) > 0,
  )

  const hasUnadoptedSites = computed((): boolean => {
    if (overview.value === null) {
      return false
    }

    return overview.value.certificates.some(
      cert => cert.sslStatus !== 'active' || cert.sslExpiresAt === null,
    )
  })

  const lastCheckedAt = computed((): string | null => {
    const timestamps = overview.value?.certificates
      .map(cert => cert.sslCheckedAt)
      .filter((value): value is string => value !== null)
      .sort()

    if (timestamps === undefined || timestamps.length === 0) {
      return null
    }

    return timestamps[timestamps.length - 1] ?? null
  })

  function stopPolling(): void {
    if (pollTimer !== null) {
      clearInterval(pollTimer)
      pollTimer = null
    }

    pollAttempts = 0
  }

  function isUpdating(): boolean {
    return isBackgroundUpdatePending.value || overview.value?.syncQueued === true
  }

  /** Keeps a running timer and its count, so that asking again and again has an end. */
  function pollWhileUpdating(): void {
    if (!isUpdating()) {
      stopPolling()

      return
    }

    pollTimer ??= setInterval(() => {
      pollAttempts++

      if (pollAttempts > MAX_POLL_ATTEMPTS) {
        giveUp()

        return
      }

      void loadOverview({ silent: true })
    }, POLL_INTERVAL_MS)
  }

  function giveUp(): void {
    stopPolling()
    isBackgroundUpdatePending.value = false

    if (overview.value !== null) {
      overview.value = { ...overview.value, syncQueued: false }
    }
  }

  async function loadOverview(options: { silent?: boolean } = {}): Promise<void> {
    const silent = options.silent === true

    if (!silent) {
      loadError.value = null
    }

    if (silent) {
      isRefreshing.value = true
    }

    try {
      overview.value = await fetchServerSslCertificates(serverId.value)

      pollWhileUpdating()
    } catch (error) {
      if (!silent) {
        loadError.value = describeApiError(error, 'Unable to load SSL certificates.')
      }
    } finally {
      isLoading.value = false
      isRefreshing.value = false
    }
  }

  async function refreshOverview(): Promise<void> {
    isRefreshing.value = true
    await loadOverview({ silent: true })
  }

  function beginBackgroundRefresh(): void {
    stopPolling()
    isBackgroundUpdatePending.value = true
    pollWhileUpdating()
  }

  watch(serverId, () => {
    isLoading.value = true
    stopPolling()
    isBackgroundUpdatePending.value = false
    void loadOverview()
  })

  onBeforeUnmount(() => {
    stopPolling()
  })

  return {
    overview,
    isLoading,
    isRefreshing,
    loadError,
    lastCheckedAt,
    hasSites,
    hasUnadoptedSites,
    isBackgroundUpdatePending,
    loadOverview,
    refreshOverview,
    beginBackgroundRefresh,
  }
}
