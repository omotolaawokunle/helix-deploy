<script setup lang="ts">
import { computed, defineAsyncComponent, onMounted, onUnmounted, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { ExternalLinkIcon } from '@lucide/vue'
import LoadErrorPanel from '@/components/common/LoadErrorPanel.vue'
import { useRouteTab } from '@/composables/useRouteTab'
import EnvironmentBadge from '@/components/common/EnvironmentBadge.vue'
import FirstVisitHint from '@/features/onboarding/components/FirstVisitHint.vue'
import ProductionWarningBanner from '@/components/common/ProductionWarningBanner.vue'
import StatusBadge from '@/components/common/StatusBadge.vue'
import { useBreadcrumbs } from '@/composables/useBreadcrumbs'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { useAuthStore } from '@/features/auth/stores/useAuthStore'
import { fetchCurrentMemberRole } from '@/features/organizations/api'
import { fetchServer } from '@/features/servers/api'
import ClaimSiteDialog from '@/features/sites/components/ClaimSiteDialog.vue'
import { presetsForSite } from '@/features/commands/sitePresets'
import { currentPathFromWebroot } from '@/features/laravel-presets/presets'
import { fetchSite } from '@/features/sites/api'
import { siteUrl } from '@/features/sites/lib/siteUrl'
import { SiteStatus } from '@/features/sites/types'
import {
  patchSiteDnsSslFromBroadcast,
  useSiteProvisioningChannel,
} from '@/features/sites/composables/useSiteProvisioningChannel'
import { TeamRole, type Server, type Site } from '@/types'
import { describeApiError } from '@/lib/api-error'

const SiteOverviewTab = defineAsyncComponent(
  () => import('@/features/sites/components/SiteOverviewTab.vue'),
)
const SiteMaintenance = defineAsyncComponent(
  () => import('@/features/sites/components/SiteMaintenance.vue'),
)
const DeploymentsTab = defineAsyncComponent(
  () => import('@/features/sites/components/DeploymentsTab.vue'),
)
const EnvVarsTab = defineAsyncComponent(
  () => import('@/features/sites/components/EnvVarsTab.vue'),
)
const NginxConfigTab = defineAsyncComponent(
  () => import('@/features/sites/components/NginxConfigTab.vue'),
)
const SiteSettingsTab = defineAsyncComponent(
  () => import('@/features/sites/components/SiteSettingsTab.vue'),
)
const SiteDnsSslTab = defineAsyncComponent(
  () => import('@/features/sites/components/SiteDnsSslTab.vue'),
)
const SiteDatabaseTab = defineAsyncComponent(
  () => import('@/features/sites/components/SiteDatabaseTab.vue'),
)
const SiteLogsTab = defineAsyncComponent(
  () => import('@/features/sites/components/SiteLogsTab.vue'),
)
const CommandRunnerTab = defineAsyncComponent(
  () => import('@/features/commands/components/CommandRunnerTab.vue'),
)

const route = useRoute()
const router = useRouter()
const authStore = useAuthStore()

const site = ref<Site | null>(null)
const server = ref<Server | null>(null)
const memberRole = ref<TeamRole | null>(null)
const isLoading = ref(true)
const loadError = ref<string | null>(null)
const isClaimDialogOpen = ref(false)
const isMaintenanceOpen = ref(false)

// Grouped by what people come to do: see what's live, ship and inspect it, then
// configure it. Nginx config now lives under Settings.
const SITE_TABS = ['overview', 'deployments', 'commands', 'logs', 'env-vars', 'database', 'dns-ssl', 'settings'] as const

// Links from before the regrouping pointed at ?tab=nginx.
if (route.query.tab === 'nginx') {
  void router.replace({ query: { ...route.query, tab: 'settings' } })
}

// The tab lives in ?tab= so a reload keeps it. Commands is only valid for users who
// may run them; until the site has loaded, accept any known tab.
const activeTab = useRouteTab('overview', () => (
  site.value === null || site.value.can?.runCommands
    ? SITE_TABS
    : SITE_TABS.filter(tab => tab !== 'commands')
))

const siteId = computed(() => String(route.params.siteId))

// From a server's site list the trail goes through that server; from Sites it does not.
useBreadcrumbs(() => {
  const domain = site.value?.domain ?? 'Site'

  if (typeof route.params.id === 'string') {
    return [
      { label: 'Servers', to: '/servers' },
      { label: server.value?.hostname ?? 'Server', to: `/servers/${route.params.id}` },
      { label: domain },
    ]
  }

  return [{ label: 'Sites', to: '/sites' }, { label: domain }]
})

// Reached as /servers/:id/sites/:siteId (from a server) or /sites/:siteId (from the
// Sites list); in the second case the server comes from the site.
const serverId = computed(() => (
  typeof route.params.id === 'string' ? route.params.id : site.value?.serverId ?? ''
))

const environmentName = computed(
  () => server.value?.environment?.label ?? server.value?.environment?.name ?? 'development',
)

const isProduction = computed(
  () => site.value?.isProduction ?? server.value?.environment?.isProduction ?? false,
)

const showDnsBadge = computed(
  () => site.value !== null
    && site.value.autoCreateDns
    && site.value.dnsStatus !== null
    && site.value.dnsStatus !== 'none',
)

const showSslBadge = computed(
  () => site.value !== null
    && site.value.enableSsl
    && site.value.sslStatus !== null
    && site.value.sslStatus !== 'none',
)

const isDiscoveredSite = computed(() => site.value?.status === SiteStatus.Discovered)

const canClaimSite = computed(
  () => memberRole.value === TeamRole.Owner || memberRole.value === TeamRole.Admin,
)

const runtimeLabel = computed(() => {
  const names: Record<string, string> = {
    php: 'PHP', nodejs: 'Node.js', python: 'Python', go: 'Go', static: 'Static', docker: 'Docker',
  }

  return names[site.value?.runtime as string] ?? site.value?.runtime ?? ''
})

let disconnectChannel: (() => void) | null = null

async function loadPage(): Promise<void> {
  isLoading.value = true
  loadError.value = null

  try {
    const knownServerId = typeof route.params.id === 'string' ? route.params.id : null

    if (knownServerId !== null) {
      const [siteData, serverData] = await Promise.all([fetchSite(siteId.value), fetchServer(knownServerId)])
      site.value = siteData
      server.value = serverData
    } else {
      site.value = await fetchSite(siteId.value)
      server.value = await fetchServer(site.value.serverId)
    }

    const orgId = authStore.currentOrg?.id
    const userId = authStore.user?.id

    if (orgId !== undefined && userId !== undefined) {
      memberRole.value = await fetchCurrentMemberRole(orgId, userId)
    }

    subscribeToSiteUpdates()
  } catch (error) {
    site.value = null
    loadError.value = describeApiError(error, 'Unable to load site.')
  } finally {
    isLoading.value = false
  }
}

function subscribeToSiteUpdates(): void {
  if (disconnectChannel !== null || serverId.value === '') {
    return
  }

  disconnectChannel = useSiteProvisioningChannel(serverId.value, {
    onDnsSslStatusChanged: (payload) => {
      if (site.value !== null) {
        patchSiteDnsSslFromBroadcast(site.value, payload)
      }
    },
  }, { autoDisconnect: false }).disconnect
}

/**
 * Save responses omit what only the page load includes (server, latest deployment);
 * keep those instead of blanking the Overview after a settings change.
 */
function handleSiteUpdated(updated: Site): void {
  site.value = {
    ...updated,
    server: updated.server !== undefined ? updated.server : site.value?.server,
    latestDeployment: updated.latestDeployment !== undefined
      ? updated.latestDeployment
      : site.value?.latestDeployment,
  }
}

onMounted(() => {
  void loadPage()
})

onUnmounted(() => {
  disconnectChannel?.()
})
</script>

<template>
  <div class="space-y-8">

    <div v-if="isLoading" class="space-y-4">
      <Skeleton class="h-8 w-64" />
      <Skeleton class="h-64 w-full" />
    </div>

    <LoadErrorPanel
      v-else-if="loadError !== null || site === null"
      :message="loadError ?? 'Site not found.'"
      @retry="loadPage()"
    />

    <template v-else>
      <!-- The one production signal on this page (plus the badge by the title). -->
      <div class="-mx-4 lg:-mx-8">
        <ProductionWarningBanner
          :resource-name="site.domain"
          :is-production="isProduction"
        />
      </div>

      <div
        v-if="isDiscoveredSite"
        class="-mx-4 lg:-mx-8"
        data-testid="discovered-site-banner"
      >
        <div class="flex flex-col gap-3 border-b bg-muted px-4 py-3 sm:flex-row sm:items-center sm:justify-between lg:px-8">
          <p class="text-sm text-muted-foreground">
            This site was discovered on the server and is not yet managed by Helix.
            Claim it to enable deployments and webhooks.
          </p>
          <Button
            v-if="canClaimSite"
            size="sm"
            data-testid="claim-site-button"
            @click="isClaimDialogOpen = true"
          >
            Claim site
          </Button>
        </div>
      </div>

      <ClaimSiteDialog
        :site="site"
        :open="isClaimDialogOpen"
        @update:open="isClaimDialogOpen = $event"
        @claimed="handleSiteUpdated"
      />

      <div class="space-y-2 border-b pb-8">
        <div class="flex flex-wrap items-center gap-3">
          <h1 class="page-title min-w-0 [overflow-wrap:anywhere]">
            {{ site.domain }}
          </h1>
          <EnvironmentBadge
            :environment="environmentName"
            :is-production="isProduction"
          />
          <a
            :href="siteUrl(site)"
            target="_blank"
            rel="noopener noreferrer"
            class="inline-flex items-center gap-1 text-sm text-primary hover:underline"
            data-testid="visit-site-link"
          >
            Visit
            <ExternalLinkIcon class="size-3.5" aria-hidden="true" />
          </a>
        </div>
        <p class="text-sm text-muted-foreground">
          on
          <RouterLink :to="`/servers/${site.serverId}`" class="text-foreground hover:underline">
            {{ site.server?.hostname ?? server?.hostname ?? 'its server' }}
          </RouterLink>
          · {{ runtimeLabel }} · {{ site.deployBranch }}
        </p>
        <!-- Each badge says what it is about; "Active Failed" alone read as the site failing. -->
        <div v-if="showDnsBadge || showSslBadge" class="flex flex-wrap gap-3 pt-1">
          <span v-if="showDnsBadge" class="inline-flex items-center gap-1.5 text-xs text-muted-foreground" data-testid="header-dns-status">
            DNS
            <StatusBadge :status="site.dnsStatus ?? 'none'" type="dns" />
          </span>
          <span v-if="showSslBadge" class="inline-flex items-center gap-1.5 text-xs text-muted-foreground" data-testid="header-ssl-status">
            SSL
            <StatusBadge :status="site.sslStatus ?? 'none'" type="ssl" />
          </span>
        </div>
      </div>

      <SiteMaintenance
        v-model:open="isMaintenanceOpen"
        :site="site"
        :is-production="isProduction"
        @updated="handleSiteUpdated"
      />

      <FirstVisitHint
        v-if="activeTab === 'overview'"
        hint-id="site-detail"
        title="Everything for this site lives here"
        description="Deploy from the Overview, follow every deployment in Deployments, and run one-off commands in this site's release from Commands. Configuration is under Settings."
      />

      <Tabs v-model="activeTab">
        <TabsList>
          <TabsTrigger value="overview">
            Overview
          </TabsTrigger>
          <TabsTrigger value="deployments">
            Deployments
          </TabsTrigger>
          <TabsTrigger v-if="site.can?.runCommands" value="commands">
            Commands
          </TabsTrigger>
          <TabsTrigger value="logs">
            Logs
          </TabsTrigger>
          <TabsTrigger value="env-vars">
            Environment
          </TabsTrigger>
          <TabsTrigger value="database">
            Database
          </TabsTrigger>
          <TabsTrigger value="dns-ssl">
            Domains &amp; SSL
          </TabsTrigger>
          <TabsTrigger value="settings">
            Settings
          </TabsTrigger>
        </TabsList>
        <TabsContent value="overview" class="mt-6">
          <SiteOverviewTab
            v-if="activeTab === 'overview'"
            :site="site"
            :is-production="isProduction"
            @navigate="activeTab = $event"
            @maintenance="isMaintenanceOpen = true"
          />
        </TabsContent>
        <TabsContent value="deployments" class="mt-6">
          <DeploymentsTab
            v-if="activeTab === 'deployments'"
            :site="site"
            :is-production="isProduction"
            :member-role="memberRole"
          />
        </TabsContent>
        <TabsContent v-if="site.can?.runCommands" value="commands" class="mt-6">
          <CommandRunnerTab
            v-if="activeTab === 'commands'"
            :server-id="serverId"
            :site-id="site.id"
            :is-production="isProduction"
            :working-directory-label="currentPathFromWebroot(site.webroot)"
            :presets="presetsForSite(site)"
          />
        </TabsContent>
        <TabsContent value="logs" class="mt-6">
          <SiteLogsTab
            v-if="activeTab === 'logs'"
            :site-id="site.id"
            :server-id="serverId"
            :runtime="site.runtime"
          />
        </TabsContent>
        <TabsContent value="env-vars" class="mt-6">
          <EnvVarsTab
            v-if="activeTab === 'env-vars'"
            :site-id="site.id"
            :server-id="serverId"
          />
        </TabsContent>
        <TabsContent value="database" class="mt-6">
          <SiteDatabaseTab
            v-if="activeTab === 'database'"
            :site-id="site.id"
            :server-id="serverId"
            :is-production="isProduction"
          />
        </TabsContent>
        <TabsContent value="dns-ssl" class="mt-6">
          <SiteDnsSslTab
            v-if="activeTab === 'dns-ssl'"
            :site="site"
            :is-production="isProduction"
            @updated="handleSiteUpdated"
          />
        </TabsContent>
        <TabsContent value="settings" class="mt-6">
          <SiteSettingsTab
            v-if="activeTab === 'settings'"
            :site="site"
            :is-production="isProduction"
            @updated="handleSiteUpdated"
          >
            <template #before-danger-zone>
              <section id="site-settings-nginx" class="scroll-mt-6 space-y-3">
                <h2 class="section-title">
                  Nginx
                </h2>
                <NginxConfigTab :site-id="site.id" />
              </section>
            </template>
          </SiteSettingsTab>
        </TabsContent>
      </Tabs>
    </template>
  </div>
</template>
