<script setup lang="ts">
import { computed, toRef } from 'vue'
import { RouterLink } from 'vue-router'
import {
  ConstructionIcon,
  ExternalLinkIcon,
  FileTextIcon,
  GitCommitHorizontalIcon,
  RocketIcon,
  TerminalIcon,
} from '@lucide/vue'
import StatusBadge from '@/components/common/StatusBadge.vue'
import { Button } from '@/components/ui/button'
import DeployNowModal from '@/features/sites/components/DeployNowModal.vue'
import { useSiteDeploy } from '@/features/sites/composables/useSiteDeploy'
import { formatSslExpiryRelative } from '@/features/sites/composables/useSslExpiryDisplay'
import { siteUrl } from '@/features/sites/lib/siteUrl'
import { currentPathFromWebroot } from '@/features/laravel-presets/presets'
import { formatRelativeTime, shortCommitHash } from '@/lib/format'
import type { Site } from '@/types'

interface Props {
  site: Site
  isProduction: boolean
}

const props = defineProps<Props>()

const emit = defineEmits<{
  navigate: [tab: string]
  maintenance: []
}>()

const { isDeployModalOpen, isDeploying, buildRunners, openDeployModal, deploy } = useSiteDeploy(toRef(props, 'site'))

const latest = computed(() => props.site.latestDeployment ?? null)
const isRollback = computed(() => latest.value?.type === 'rollback')
const canDeploy = computed(() => props.site.can?.deploy === true)
const isDeployable = computed(() => props.site.status === 'active')

const sslExpiry = computed(() => (
  props.site.sslStatus === 'active' ? formatSslExpiryRelative(props.site.sslExpiresAt) : null
))

const runtimeLabel = computed(() => {
  const runtime = props.site.runtime as string
  const names: Record<string, string> = {
    php: 'PHP', nodejs: 'Node.js', python: 'Python', go: 'Go', static: 'Static', docker: 'Docker',
  }
  const name = names[runtime] ?? runtime

  return runtime === 'php' && props.site.phpVersion ? `${name} ${props.site.phpVersion}` : name
})
</script>

<template>
  <div class="space-y-6" data-testid="site-overview">
    <!-- What is live, and the one action most people come here for. -->
    <section class="panel space-y-4 p-6" aria-labelledby="overview-live-heading">
      <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div class="min-w-0 space-y-2">
          <h2 id="overview-live-heading" class="section-title">
            Latest deployment
          </h2>

          <template v-if="latest">
            <div class="flex flex-wrap items-center gap-2">
              <StatusBadge :status="latest.status" type="deployment" />
              <span v-if="isRollback" class="text-xs text-muted-foreground">Rollback</span>
              <span class="text-sm text-muted-foreground">
                {{ formatRelativeTime(latest.finishedAt ?? latest.createdAt) }}
                <template v-if="latest.triggeredByName">· by {{ latest.triggeredByName }}</template>
              </span>
            </div>
            <p class="flex min-w-0 items-center gap-2 text-sm">
              <GitCommitHorizontalIcon class="size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
              <span class="shrink-0 font-mono text-xs">{{ shortCommitHash(latest.commitHash) }}</span>
              <span class="shrink-0 text-xs text-muted-foreground">{{ latest.branch }}</span>
              <span v-if="latest.commitMessage" class="truncate" :title="latest.commitMessage">
                {{ latest.commitMessage }}
              </span>
            </p>
            <RouterLink
              :to="`/deployments/${latest.id}`"
              class="inline-block text-sm text-primary hover:underline"
            >
              {{ latest.status === 'failed' ? 'See why it failed' : 'View deployment' }}
            </RouterLink>
          </template>

          <p v-else class="text-sm text-muted-foreground">
            Not deployed yet.
          </p>
        </div>

        <Button
          v-if="canDeploy && isDeployable"
          class="shrink-0"
          data-testid="overview-deploy-button"
          @click="openDeployModal"
        >
          <RocketIcon class="mr-2 size-4" aria-hidden="true" />
          Deploy now
        </Button>
      </div>

      <p
        v-if="site.queuedDeploy"
        class="rounded-md bg-muted px-3 py-2 text-sm text-muted-foreground"
        role="status"
      >
        A push to <span class="font-medium text-foreground">{{ site.queuedDeploy.branch }}</span>{{ ' ' }}<span v-if="site.queuedDeploy.commitHash" class="font-mono">({{ shortCommitHash(site.queuedDeploy.commitHash) }})</span>
        is waiting and will deploy when the current deployment finishes.
      </p>
    </section>

    <div class="grid gap-6 md:grid-cols-2 xl:grid-cols-3">
      <!-- Is it reachable, and is anything about to expire? -->
      <section class="panel space-y-4 p-6" aria-labelledby="overview-health-heading">
        <h2 id="overview-health-heading" class="section-title">
          Status
        </h2>
        <dl class="grid grid-cols-[auto_1fr] items-center gap-x-6 gap-y-3 text-sm">
          <dt class="text-muted-foreground">
            Site
          </dt>
          <dd><StatusBadge :status="site.status" type="site" /></dd>

          <template v-if="site.autoCreateDns || (site.dnsStatus && site.dnsStatus !== 'none')">
            <dt class="text-muted-foreground">
              DNS
            </dt>
            <dd><StatusBadge :status="site.dnsStatus ?? 'none'" type="dns" /></dd>
          </template>

          <template v-if="site.enableSsl || (site.sslStatus && site.sslStatus !== 'none')">
            <dt class="text-muted-foreground">
              SSL
            </dt>
            <dd class="flex flex-wrap items-center gap-2">
              <StatusBadge :status="site.sslStatus ?? 'none'" type="ssl" />
              <span v-if="sslExpiry" class="text-muted-foreground">expires {{ sslExpiry }}</span>
            </dd>
          </template>
        </dl>
        <button
          v-if="site.dnsError || site.sslError"
          type="button"
          class="text-sm text-primary hover:underline"
          @click="emit('navigate', 'dns-ssl')"
        >
          See the DNS &amp; SSL problem
        </button>
      </section>

      <!-- Where it lives and what it runs. -->
      <section class="panel space-y-4 p-6" aria-labelledby="overview-details-heading">
        <h2 id="overview-details-heading" class="section-title">
          Address and server
        </h2>
        <dl class="grid grid-cols-[auto_1fr] gap-x-6 gap-y-3 text-sm">
          <dt class="text-muted-foreground">
            Address
          </dt>
          <dd class="min-w-0 [overflow-wrap:anywhere]">
            <a :href="siteUrl(site)" target="_blank" rel="noopener noreferrer" class="text-primary hover:underline">
              {{ siteUrl(site) }}
            </a>
            <span v-if="site.aliases.length" class="block text-xs text-muted-foreground">
              also {{ site.aliases.join(', ') }}
            </span>
            <button type="button" class="block text-xs text-primary hover:underline" @click="emit('navigate', 'dns-ssl')">
              Change domains
            </button>
          </dd>

          <dt class="text-muted-foreground">
            Server
          </dt>
          <dd class="min-w-0 [overflow-wrap:anywhere]">
            <RouterLink :to="`/servers/${site.serverId}`" class="text-primary hover:underline">
              {{ site.server?.hostname ?? 'View server' }}
            </RouterLink>
          </dd>

          <dt class="text-muted-foreground">
            Release path
          </dt>
          <dd class="min-w-0 font-mono text-xs [overflow-wrap:anywhere]">
            {{ currentPathFromWebroot(site.webroot) }}
          </dd>
        </dl>
      </section>

      <!-- Where the code comes from and how it ships. -->
      <section class="panel space-y-4 p-6" aria-labelledby="overview-deploys-heading">
        <h2 id="overview-deploys-heading" class="section-title">
          Deploys
        </h2>
        <dl class="grid grid-cols-[auto_1fr] gap-x-6 gap-y-3 text-sm">
          <template v-if="site.repositoryUrl">
            <dt class="text-muted-foreground">
              Repository
            </dt>
            <dd class="min-w-0 font-mono text-xs [overflow-wrap:anywhere]">
              {{ site.repositoryUrl }} <span class="text-muted-foreground">({{ site.deployBranch }})</span>
            </dd>
          </template>

          <dt class="text-muted-foreground">
            Auto deploy
          </dt>
          <dd>{{ site.autoDeployEnabled ? `On, from pushes to ${site.deployBranch}` : 'Off' }}</dd>

          <dt class="text-muted-foreground">
            Runtime
          </dt>
          <dd>{{ runtimeLabel }}</dd>
        </dl>
      </section>
    </div>

    <nav class="flex flex-wrap gap-2" aria-label="Site shortcuts">
      <Button variant="outline" size="sm" as-child>
        <a :href="siteUrl(site)" target="_blank" rel="noopener noreferrer">
          <ExternalLinkIcon class="mr-2 size-4" aria-hidden="true" />
          Visit site
        </a>
      </Button>
      <Button v-if="site.can?.runCommands" variant="outline" size="sm" @click="emit('navigate', 'commands')">
        <TerminalIcon class="mr-2 size-4" aria-hidden="true" />
        Run a command
      </Button>
      <Button variant="outline" size="sm" @click="emit('navigate', 'logs')">
        <FileTextIcon class="mr-2 size-4" aria-hidden="true" />
        View logs
      </Button>
      <Button
        v-if="site.can?.deploy && site.status === 'active' && !site.maintenance?.enabled && !site.maintenance?.pending"
        variant="outline"
        size="sm"
        data-testid="open-maintenance"
        @click="emit('maintenance')"
      >
        <ConstructionIcon class="mr-2 size-4" aria-hidden="true" />
        Maintenance mode
      </Button>
    </nav>

    <DeployNowModal
      v-model:open="isDeployModalOpen"
      :site="site"
      :is-production="isProduction"
      :is-submitting="isDeploying"
      :build-runners="buildRunners"
      @submit="deploy"
    />
  </div>
</template>
