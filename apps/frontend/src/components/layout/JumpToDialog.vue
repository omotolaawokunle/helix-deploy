<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useDebounceFn, useEventListener } from '@vueuse/core'
import { ListboxFilter } from 'reka-ui'
import { FolderKanbanIcon, GlobeIcon, SearchIcon, ServerIcon } from '@lucide/vue'
import {
  CommandDialog,
  CommandGroup,
  CommandItem,
  CommandList,
} from '@/components/ui/command'
import { InputGroup, InputGroupAddon } from '@/components/ui/input-group'
import { useActiveOrg } from '@/composables/useActiveOrg'
import { fetchProjects } from '@/features/projects/api'
import type { ProjectRecord } from '@/features/projects/types'
import { fetchServers } from '@/features/servers/api'
import { fetchOrgSites } from '@/features/sites/api'
import type { Server, Site } from '@/types'

/** Results per type. The API does the matching, so this is all that is fetched. */
const RESULTS_PER_TYPE = 5
const SEARCH_DELAY_MS = 200

const router = useRouter()
const { orgId } = useActiveOrg()

const isOpen = ref(false)
const query = ref('')
const isLoading = ref(false)
const hasLoadError = ref(false)
const sites = ref<Site[]>([])
const servers = ref<Server[]>([])
const projects = ref<ProjectRecord[]>([])

const isMac = typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.userAgent)
const shortcutLabel = isMac ? '⌘K' : 'Ctrl K'

const groupClass = '[&_[data-slot=command-group-heading]]:px-2 [&_[data-slot=command-group-heading]]:py-1.5 [&_[data-slot=command-group-heading]]:text-xs [&_[data-slot=command-group-heading]]:font-medium [&_[data-slot=command-group-heading]]:text-muted-foreground'

const hasResults = computed(
  () => sites.value.length + servers.value.length + projects.value.length > 0,
)

// Each search bumps this, so a slow response for an older query cannot
// overwrite the results of a newer one.
let latestRequest = 0

async function search(term: string): Promise<void> {
  if (orgId.value === null) {
    return
  }

  const request = ++latestRequest
  const options = { search: term, perPage: RESULTS_PER_TYPE }
  isLoading.value = true

  const [siteResult, serverResult, projectResult] = await Promise.allSettled([
    fetchOrgSites(orgId.value, options),
    fetchServers(orgId.value, options),
    fetchProjects(orgId.value, options),
  ])

  if (request !== latestRequest) {
    return
  }

  sites.value = siteResult.status === 'fulfilled' ? siteResult.value : []
  servers.value = serverResult.status === 'fulfilled' ? serverResult.value : []
  projects.value = projectResult.status === 'fulfilled' ? projectResult.value : []
  hasLoadError.value = [siteResult, serverResult, projectResult].some(result => result.status === 'rejected')
  isLoading.value = false
}

const searchSoon = useDebounceFn((term: string) => search(term), SEARCH_DELAY_MS)

watch(query, (term) => {
  void searchSoon(term)
})

// Opening shows the most recent of each type before anything is typed.
watch(isOpen, (open) => {
  if (open) {
    query.value = ''
    void search('')
  }
})

useEventListener(window, 'keydown', (event: KeyboardEvent) => {
  if (event.key.toLowerCase() === 'k' && (event.metaKey || event.ctrlKey)) {
    event.preventDefault()
    isOpen.value = !isOpen.value
  }
})

function go(path: string): void {
  isOpen.value = false
  void router.push(path)
}
</script>

<template>
  <button
    type="button"
    class="flex h-8 shrink-0 items-center gap-2 rounded-md border border-input bg-background px-2.5 text-sm text-muted-foreground transition-colors hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring sm:w-56"
    data-testid="jump-to-trigger"
    @click="isOpen = true"
  >
    <SearchIcon class="size-4 shrink-0" aria-hidden="true" />
    <span class="hidden sm:inline">Jump to…</span>
    <span class="sr-only sm:hidden">Jump to a site, server or project</span>
    <kbd class="ml-auto hidden rounded border px-1.5 font-mono text-[11px] sm:inline">{{ shortcutLabel }}</kbd>
  </button>

  <CommandDialog
    v-model:open="isOpen"
    title="Jump to"
    description="Find a site, server or project by name."
  >
    <!-- Our own filter field: the API matches, so the list must not filter again by visible text. -->
    <div class="p-1 pb-0">
      <InputGroup class="h-8! rounded-lg! border-input/30 bg-input/30 shadow-none! *:data-[slot=input-group-addon]:pl-2!">
        <ListboxFilter
          v-model="query"
          auto-focus
          placeholder="Find a site, server or project…"
          aria-label="Find a site, server or project"
          class="w-full bg-transparent px-1.5 text-sm outline-none"
          data-slot="input-group-control"
          data-testid="jump-to-input"
        />
        <InputGroupAddon>
          <SearchIcon class="size-4 shrink-0 opacity-50" />
        </InputGroupAddon>
      </InputGroup>
    </div>
    <CommandList>
      <p v-if="isLoading && !hasResults" class="py-6 text-center text-sm text-muted-foreground">
        Searching…
      </p>
      <p v-else-if="!hasResults" class="py-6 text-center text-sm text-muted-foreground">
        {{ hasLoadError ? 'Search failed. Try again.' : query.trim() === '' ? 'No sites, servers or projects yet.' : 'Nothing matches that name.' }}
      </p>
      <template v-else>

        <CommandGroup v-if="sites.length > 0" heading="Sites" :class="groupClass">
          <CommandItem
            v-for="site in sites"
            :key="site.id"
            :value="`site-${site.id}`"
            @select="go(`/sites/${site.id}`)"
          >
            <GlobeIcon aria-hidden="true" />
            <span class="truncate">{{ site.domain }}</span>
            <span v-if="site.server?.hostname" class="ml-auto truncate text-xs text-muted-foreground">
              {{ site.server.hostname }}
            </span>
          </CommandItem>
        </CommandGroup>

        <CommandGroup v-if="servers.length > 0" heading="Servers" :class="groupClass">
          <CommandItem
            v-for="server in servers"
            :key="server.id"
            :value="`server-${server.id}`"
            @select="go(`/servers/${server.id}`)"
          >
            <ServerIcon aria-hidden="true" />
            <span class="truncate">{{ server.hostname }}</span>
            <span class="ml-auto font-mono text-xs text-muted-foreground">{{ server.ipAddress }}</span>
          </CommandItem>
        </CommandGroup>

        <CommandGroup v-if="projects.length > 0" heading="Projects" :class="groupClass">
          <CommandItem
            v-for="project in projects"
            :key="project.id"
            :value="`project-${project.id}`"
            @select="go(`/projects/${project.id}`)"
          >
            <FolderKanbanIcon aria-hidden="true" />
            <span class="truncate">{{ project.name }}</span>
          </CommandItem>
        </CommandGroup>
      </template>
    </CommandList>
  </CommandDialog>
</template>
