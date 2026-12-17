<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import LoadErrorPanel from '@/components/common/LoadErrorPanel.vue'
import { useBreadcrumbs } from '@/composables/useBreadcrumbs'
import PageHeader from '@/components/layout/PageHeader.vue'
import { Skeleton } from '@/components/ui/skeleton'
import ProvisioningLogViewer from '@/features/servers/components/ProvisioningLogViewer.vue'
import { useProvisioningChannel } from '@/features/servers/composables/useProvisioningChannel'
import { useServersStore } from '@/features/servers/stores/useServersStore'
import type { Server } from '@/types'
import { fetchProvisioningLog } from '@/features/servers/api'
import type { ProvisioningLog } from '@/features/servers/types'
import { describeApiError, toastApiError } from '@/lib/api-error'

const route = useRoute()
const serversStore = useServersStore()

const server = ref<Server | null>(null)
const isLoading = ref(true)
const loadError = ref<string | null>(null)
const status = ref<ProvisioningLog['status']>('waiting')
const lines = ref<ProvisioningLog['lines']>([])
const logLines = computed(() => lines.value.map(({ line }) => line))
// Saved lines go before live ones, which the viewer only handles from the start.
const viewerKey = ref(0)

const serverId = computed(() => String(route.params.id))

useBreadcrumbs(() => [
  { label: 'Servers', to: '/servers' },
  { label: server.value?.hostname ?? 'Server', to: `/servers/${serverId.value}` },
  { label: 'Provisioning' },
])
const runId = ref(typeof route.query.runId === 'string' ? route.query.runId : null)

const pageDescription = computed(() => {
  const base = 'Output from the provisioning run.'

  if (runId.value === null) {
    return base
  }

  return `${base} Run ID: ${runId.value}`
})

async function loadServer(options: { silent?: boolean } = {}): Promise<void> {
  isLoading.value = options.silent !== true
  loadError.value = null

  try {
    server.value = (await serversStore.getById(serverId.value)) ?? null

    if (server.value === null) {
      loadError.value = 'Server not found.'
    }
  } catch (error) {
    server.value = null
    loadError.value = describeApiError(error, 'Unable to load server.')
  } finally {
    isLoading.value = false
  }
}

function isOtherRun(id: string): boolean {
  return runId.value !== null && id !== runId.value
}

async function loadLog(): Promise<void> {
  try {
    const log = await fetchProvisioningLog(serverId.value, runId.value)
    const known = new Set(log.lines.map(({ id }) => id))

    runId.value ??= log.runId
    // Lines that arrived while this was loading come after the saved ones.
    lines.value = [...log.lines, ...lines.value.filter(({ id }) => !known.has(id))]
    viewerKey.value += 1

    if (status.value !== 'completed' && status.value !== 'failed') {
      status.value = log.status
    }
  } catch (error) {
    toastApiError('Unable to load the earlier output', error)
  }
}

useProvisioningChannel(serverId.value, {
  onLogLine: (payload) => {
    if (isOtherRun(payload.runId) || lines.value.some(({ id }) => id === payload.lineId)) {
      return
    }

    runId.value ??= payload.runId
    lines.value.push({ id: payload.lineId, line: payload.line })
  },
  onCompleted: (payload) => {
    if (isOtherRun(payload.runId)) {
      return
    }

    status.value = 'completed'
    void loadServer({ silent: true })
  },
  onFailed: (payload) => {
    if (!isOtherRun(payload.runId)) {
      status.value = 'failed'
    }
  },
  onSubscribed: () => {
    void loadLog()
  },
})

onMounted(() => {
  void loadServer()
  void loadLog()
})
</script>

<template>
  <div class="space-y-8">

    <div v-if="isLoading" class="space-y-4">
      <Skeleton class="h-8 w-72" />
      <Skeleton class="h-96 w-full rounded-lg" />
    </div>

    <LoadErrorPanel
      v-else-if="loadError !== null"
      :message="loadError ?? ''"
      @retry="loadServer()"
    />

    <template v-else>
      <PageHeader
        :title="`Provisioning ${server?.hostname ?? 'server'}`"
        :description="pageDescription"
      />

      <ProvisioningLogViewer
        :key="viewerKey"
        :lines="logLines"
        title="Provisioning output"
        :is-complete="status === 'completed'"
        :is-failed="status === 'failed'"
      />
    </template>
  </div>
</template>
