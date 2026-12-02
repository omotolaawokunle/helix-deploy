<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import { GlobeIcon, SearchIcon } from '@lucide/vue'
import { useDebounceFn } from '@vueuse/core'
import EmptyState from '@/components/common/EmptyState.vue'
import LoadErrorPanel from '@/components/common/LoadErrorPanel.vue'
import StatusBadge from '@/components/common/StatusBadge.vue'
import TableSkeleton from '@/components/common/TableSkeleton.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from '@/components/ui/table'
import { useActiveOrg } from '@/composables/useActiveOrg'
import { fetchOrgSites } from '@/features/sites/api'
import { formatSslExpiryRelative } from '@/features/sites/composables/useSslExpiryDisplay'
import { describeApiError } from '@/lib/api-error'
import { formatRelativeTime, shortCommitHash } from '@/lib/format'
import type { Site } from '@/types'

const router = useRouter()
const { orgId } = useActiveOrg()

const sites = ref<Site[]>([])
const isLoading = ref(true)
const loadError = ref<string | null>(null)
const search = ref('')

const isSearching = computed(() => search.value.trim() !== '')

async function loadSites(): Promise<void> {
  if (orgId.value === null) {
    return
  }

  isLoading.value = true
  loadError.value = null

  try {
    sites.value = await fetchOrgSites(orgId.value, { search: search.value })
  } catch (error) {
    loadError.value = describeApiError(error, 'Unable to load sites.')
  } finally {
    isLoading.value = false
  }
}

const searchSites = useDebounceFn(() => void loadSites(), 250)

watch(search, () => void searchSites())
watch(orgId, () => void loadSites())

function runtimeLabel(runtime: string): string {
  const names: Record<string, string> = {
    php: 'PHP', nodejs: 'Node.js', python: 'Python', go: 'Go', static: 'Static', docker: 'Docker',
  }

  return names[runtime] ?? runtime
}

function sslExpiry(site: Site): string | null {
  return site.sslStatus === 'active' ? formatSslExpiryRelative(site.sslExpiresAt) : null
}

onMounted(() => {
  void loadSites()
})
</script>

<template>
  <div class="space-y-6">
    <PageHeader
      title="Sites"
      description="Every site across your servers, with what was deployed last."
    />

    <div class="relative max-w-sm">
      <SearchIcon class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" aria-hidden="true" />
      <Input
        v-model="search"
        type="search"
        class="pl-9"
        placeholder="Search by domain"
        aria-label="Search sites by domain"
        data-testid="sites-search"
      />
    </div>

    <LoadErrorPanel
      v-if="loadError !== null"
      :message="loadError"
      @retry="loadSites()"
    />

    <EmptyState
      v-else-if="!isLoading && sites.length === 0 && !isSearching"
      :icon="GlobeIcon"
      title="No sites yet"
      description="Sites are added to a server. Open a server and use Add site, or claim one Helix discovered there."
      data-testid="sites-empty"
      @action="router.push('/servers')"
    >
      Go to servers
    </EmptyState>

    <div v-else class="panel overflow-hidden">
      <Table>
        <TableHeader>
          <TableRow>
            <TableHead>Site</TableHead>
            <TableHead>Last deployment</TableHead>
            <TableHead class="hidden md:table-cell">
              SSL
            </TableHead>
            <TableHead class="hidden lg:table-cell">
              Runtime
            </TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          <TableSkeleton v-if="isLoading" :columns="4" :rows="5" />
          <TableRow v-else-if="sites.length === 0">
            <TableCell colspan="4" class="py-8 text-center text-muted-foreground">
              No sites match “{{ search.trim() }}”.
            </TableCell>
          </TableRow>
          <template v-else>
            <TableRow
              v-for="site in sites"
              :key="site.id"
              class="transition-colors duration-200 hover:bg-muted/40"
              data-testid="sites-row"
            >
              <!-- Domains wrap: they are the name the user chose for the site. -->
              <TableCell class="min-w-[12rem] max-w-[28rem] whitespace-normal [overflow-wrap:anywhere]">
                <RouterLink :to="`/sites/${site.id}`" class="font-medium text-primary hover:underline">
                  {{ site.domain }}
                </RouterLink>
                <p class="mt-0.5 flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                  <span>{{ site.server?.hostname ?? 'Unknown server' }}</span>
                  <span v-if="site.isProduction" class="font-medium text-destructive">Production</span>
                  <span v-if="site.maintenance?.enabled" class="font-medium text-yellow-700 dark:text-yellow-300">Maintenance</span>
                  <StatusBadge v-if="site.status !== 'active'" :status="site.status" type="site" />
                </p>
              </TableCell>
              <TableCell class="whitespace-normal">
                <template v-if="site.latestDeployment">
                  <div class="flex flex-wrap items-center gap-2">
                    <StatusBadge :status="site.latestDeployment.status" type="deployment" />
                    <span class="text-xs text-muted-foreground">
                      {{ formatRelativeTime(site.latestDeployment.finishedAt ?? site.latestDeployment.createdAt) }}
                    </span>
                  </div>
                  <RouterLink
                    :to="`/deployments/${site.latestDeployment.id}`"
                    class="mt-0.5 block max-w-[20rem] truncate font-mono text-xs text-muted-foreground hover:underline"
                    :title="site.latestDeployment.commitMessage ?? undefined"
                  >
                    {{ shortCommitHash(site.latestDeployment.commitHash) }}
                    <span class="font-sans">{{ site.latestDeployment.commitMessage }}</span>
                  </RouterLink>
                </template>
                <span v-else class="text-sm text-muted-foreground">Not deployed yet</span>
              </TableCell>
              <TableCell class="hidden md:table-cell">
                <div v-if="site.enableSsl || (site.sslStatus && site.sslStatus !== 'none')" class="flex flex-wrap items-center gap-2">
                  <StatusBadge :status="site.sslStatus ?? 'none'" type="ssl" />
                  <span v-if="sslExpiry(site)" class="text-xs text-muted-foreground">{{ sslExpiry(site) }}</span>
                </div>
                <span v-else class="text-sm text-muted-foreground">Off</span>
              </TableCell>
              <TableCell class="hidden lg:table-cell">
                {{ runtimeLabel(site.runtime) + (site.runtime === 'php' && site.phpVersion ? ` ${site.phpVersion}` : '') }}
              </TableCell>
            </TableRow>
          </template>
        </TableBody>
      </Table>
    </div>

    <p v-if="!isLoading && sites.length > 0" class="text-xs text-muted-foreground">
      To add a site, open the server it should run on.
      <Button variant="link" size="sm" class="h-auto p-0 text-xs" as-child>
        <RouterLink to="/servers">
          Go to servers
        </RouterLink>
      </Button>
    </p>
  </div>
</template>
