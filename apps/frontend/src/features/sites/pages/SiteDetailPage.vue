<script setup lang="ts">
import { computed, defineAsyncComponent, onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import LoadErrorPanel from '@/components/common/LoadErrorPanel.vue'
import { useRouteTab } from '@/composables/useRouteTab'
import EnvironmentBadge from '@/components/common/EnvironmentBadge.vue'
import FirstVisitHint from '@/features/onboarding/components/FirstVisitHint.vue'
import ProductionWarningBanner from '@/components/common/ProductionWarningBanner.vue'
import StatusBadge from '@/components/common/StatusBadge.vue'
import BackLink from '@/components/layout/BackLink.vue'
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
import { SiteStatus } from '@/features/sites/types'
import {
  patchSiteDnsSslFromBroadcast,
  useSiteProvisioningChannel,
} from '@/features/sites/composables/useSiteProvisioningChannel'
import { TeamRole, type Server, type Site } from '@/types'
import { describeApiError } from '@/lib/api-error'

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
const authStore = useAuthStore()

const site = ref<Site | null>(null)
const server = ref<Server | null>(null)
const memberRole = ref<TeamRole | null>(null)
const isLoading = ref(true)
const loadError = ref<string | null>(null)
const isClaimDialogOpen = ref(false)

const SITE_TABS = ['deployments', 'logs', 'commands', 'env-vars', 'database', 'nginx', 'dns-ssl', 'settings'] as const

// The tab lives in ?tab= so a reload keeps it. Commands is only valid for users who
// may run them; until the site has loaded, accept any known tab.
const activeTab = useRouteTab('deployments', () => (
  site.value === null || site.value.can?.runCommands
    ? SITE_TABS
    : SITE_TABS.filter(tab => tab !== 'commands')
))

const serverId = computed(() => String(route.params.id))
const siteId = computed(() => String(route.params.siteId))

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

async function loadPage(): Promise<void> {
  isLoading.value = true
  loadError.value = null

  try {
    const [siteData, serverData] = await Promise.all([
      fetchSite(siteId.value),
      fetchServer(serverId.value),
    ])

    site.value = siteData
    server.value = serverData

    const orgId = authStore.currentOrg?.id
    const userId = authStore.user?.id

    if (orgId !== undefined && userId !== undefined) {
      memberRole.value = await fetchCurrentMemberRole(orgId, userId)
    }
  } catch (error) {
    site.value = null
    loadError.value = describeApiError(error, 'Unable to load site.')
  } finally {
    isLoading.value = false
  }
}

function handleSiteUpdated(updated: Site): void {
  site.value = updated
}

onMounted(() => {
  void loadPage()

  useSiteProvisioningChannel(serverId.value, {
    onDnsSslStatusChanged: (payload) => {
      if (site.value !== null) {
        patchSiteDnsSslFromBroadcast(site.value, payload)
      }
    },
  })
})
</script>

<template>
  <div class="space-y-8">
    <BackLink :to="`/servers/${serverId}`" label="Back to server" />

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

      <div class="flex flex-col gap-4 border-b pb-8 sm:flex-row sm:items-start sm:justify-between">
        <div class="space-y-2">
          <div class="flex flex-wrap items-center gap-3">
            <h1 class="page-title">
              {{ site.domain }}
            </h1>
            <EnvironmentBadge
              :environment="environmentName"
              :is-production="isProduction"
            />
          </div>
          <p class="text-sm text-muted-foreground">
            {{ site.deployBranch }} · {{ site.runtime }}
          </p>
          <div v-if="showDnsBadge || showSslBadge" class="flex flex-wrap gap-2 pt-1">
            <StatusBadge
              v-if="showDnsBadge"
              :status="site.dnsStatus ?? 'none'"
              type="dns"
            />
            <StatusBadge
              v-if="showSslBadge"
              :status="site.sslStatus ?? 'none'"
              type="ssl"
            />
          </div>
        </div>
      </div>

      <FirstVisitHint
        hint-id="site-detail"
        title="Deploy from this page"
        description="Use the Deployments tab to trigger deploys and watch logs stream in real time. Production environments require confirmation before deploy or rollback."
      />

      <Tabs v-model="activeTab">
        <TabsList>
          <TabsTrigger value="deployments">
            Deployments
          </TabsTrigger>
          <TabsTrigger value="logs">
            Logs
          </TabsTrigger>
          <TabsTrigger v-if="site.can?.runCommands" value="commands">
            Commands
          </TabsTrigger>
          <TabsTrigger value="env-vars">
            Environment Variables
          </TabsTrigger>
          <TabsTrigger value="database">
            Database
          </TabsTrigger>
          <TabsTrigger value="nginx">
            Nginx Config
          </TabsTrigger>
          <TabsTrigger value="dns-ssl">
            DNS &amp; SSL
          </TabsTrigger>
          <TabsTrigger value="settings">
            Settings
          </TabsTrigger>
        </TabsList>
        <TabsContent value="deployments" class="mt-6">
          <DeploymentsTab
            v-if="activeTab === 'deployments'"
            :site="site"
            :is-production="isProduction"
            :member-role="memberRole"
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
        <TabsContent value="nginx" class="mt-6">
          <NginxConfigTab v-if="activeTab === 'nginx'" :site-id="site.id" />
        </TabsContent>
        <TabsContent value="dns-ssl" class="mt-6">
          <SiteDnsSslTab
            v-if="activeTab === 'dns-ssl'"
            :site="site"
            @updated="handleSiteUpdated"
          />
        </TabsContent>
        <TabsContent value="settings" class="mt-6">
          <SiteSettingsTab
            v-if="activeTab === 'settings'"
            :site="site"
            :is-production="isProduction"
            @updated="handleSiteUpdated"
          />
        </TabsContent>
      </Tabs>
    </template>
  </div>
</template>
