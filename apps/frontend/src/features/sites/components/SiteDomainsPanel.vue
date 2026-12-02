<script setup lang="ts">
import { computed, onUnmounted, ref, watch } from 'vue'
import { PlusIcon, XIcon } from '@lucide/vue'
import { toast } from 'vue-sonner'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { fetchSite, updateSiteDomains } from '@/features/sites/api'
import { extractApiErrorMessage } from '@/lib/api-error'
import type { Site, SiteRedirect } from '@/types'

interface Props {
  site: Site
  isProduction?: boolean
}

const props = withDefaults(defineProps<Props>(), { isProduction: false })
const emit = defineEmits<{ updated: [site: Site] }>()

type NameMode = 'serve' | 'redirect'

interface OtherName {
  key: number
  name: string
  mode: NameMode
}

const POLL_MS = 3000

const domain = ref('')
const otherNames = ref<OtherName[]>([])
const redirects = ref<Array<SiteRedirect & { key: number }>>([])
const keepOldDomain = ref(true)
const replaceNginxConfig = ref(false)
const isSaving = ref(false)
const error = ref<string | null>(null)
let nextKey = 0
let timer: ReturnType<typeof setTimeout> | undefined

const canEdit = computed(() => props.site.can?.update === true && props.site.status === 'active')
const isApplying = computed(() => props.site.domainUpdate?.status === 'applying')
const failure = computed(() => (props.site.domainUpdate?.status === 'failed' ? props.site.domainUpdate : null))
const nginxWasEdited = computed(() => failure.value?.code === 'nginx_edited')

const normalizedDomain = computed(() => domain.value.trim().toLowerCase())
const domainChanges = computed(() => normalizedDomain.value !== '' && normalizedDomain.value !== props.site.domain)
const oldDomainIsListed = computed(() => otherNames.value.some(entry => entry.name.trim().toLowerCase() === props.site.domain))

/** A failed change is shown again, so it can be corrected instead of retyped. */
function reset(): void {
  const source = failure.value ?? props.site
  domain.value = source.domain
  otherNames.value = [
    ...source.aliases.map(name => ({ key: nextKey++, name, mode: 'serve' as const })),
    ...source.redirectDomains.map(name => ({ key: nextKey++, name, mode: 'redirect' as const })),
  ]
  redirects.value = source.redirects.map(redirect => ({ ...redirect, key: nextKey++ }))
  keepOldDomain.value = true
  replaceNginxConfig.value = false
  error.value = null
}

function namesWith(mode: NameMode): string[] {
  return otherNames.value
    .filter(entry => entry.mode === mode && entry.name.trim() !== '')
    .map(entry => entry.name.trim().toLowerCase())
}

async function save(): Promise<void> {
  isSaving.value = true
  error.value = null

  try {
    const redirectDomains = namesWith('redirect')

    if (domainChanges.value && keepOldDomain.value && !oldDomainIsListed.value) {
      redirectDomains.push(props.site.domain)
    }

    const updated = await updateSiteDomains(props.site.id, {
      domain: normalizedDomain.value,
      aliases: namesWith('serve'),
      redirectDomains,
      redirects: redirects.value
        .filter(redirect => redirect.from.trim() !== '' || redirect.to.trim() !== '')
        .map(({ from, to, status }) => ({ from: from.trim(), to: to.trim(), status })),
      replaceNginxConfig: replaceNginxConfig.value,
    })
    emit('updated', updated)
  } catch (exception) {
    error.value = extractApiErrorMessage(exception, 'Unable to save the domains.')
  } finally {
    isSaving.value = false
  }
}

async function poll(): Promise<void> {
  try {
    const site = await fetchSite(props.site.id)

    if (site.domainUpdate?.status !== 'applying') {
      emit('updated', site)

      if (site.domainUpdate === null) {
        toast.success('Domains updated.')
      }

      return
    }
  } catch {
    // Try again: the change goes on without this page.
  }

  timer = setTimeout(() => void poll(), POLL_MS)
}

watch(() => [props.site.id, JSON.stringify([
  props.site.domain,
  props.site.aliases,
  props.site.redirectDomains,
  props.site.redirects,
  props.site.domainUpdate,
])], () => {
  clearTimeout(timer)

  if (isApplying.value) {
    timer = setTimeout(() => void poll(), POLL_MS)
  } else {
    reset()
  }
}, { immediate: true })

onUnmounted(() => clearTimeout(timer))
</script>

<template>
  <section class="panel space-y-6 p-6" data-testid="site-domains-panel">
    <div class="space-y-1">
      <h2 class="section-label">
        Domains and redirects
      </h2>
      <p class="text-sm text-muted-foreground">
        Point each domain to this server before adding it, so its certificate can be issued.
      </p>
    </div>

    <p v-if="isApplying" class="rounded-lg bg-muted px-4 py-3 text-sm" role="status" data-testid="domains-applying">
      Applying the change on the server. The site keeps running.
    </p>
    <div
      v-else-if="failure !== null"
      class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-3 text-sm"
      role="alert"
      data-testid="domains-failed"
    >
      <p class="font-medium">
        The last change was not applied. The site still uses {{ site.domain }}.
      </p>
      <p class="mt-1 whitespace-pre-wrap break-words text-muted-foreground">
        {{ failure.error }}
      </p>
    </div>

    <form class="space-y-6" @submit.prevent="save">
      <fieldset :disabled="!canEdit || isApplying || isSaving" class="space-y-6">
        <div class="space-y-2">
          <Label for="site-domain">Main domain</Label>
          <Input id="site-domain" v-model="domain" autocomplete="off" spellcheck="false" data-testid="site-domain-input" />
        </div>

        <div v-if="domainChanges" class="space-y-3 rounded-lg border p-4 text-sm" data-testid="domain-change-notes">
          <div v-if="!oldDomainIsListed" class="flex items-start gap-3">
            <input id="keep-old-domain" v-model="keepOldDomain" type="checkbox" class="mt-0.5 rounded border-input">
            <div>
              <Label for="keep-old-domain">Redirect {{ site.domain }} to the new domain</Label>
              <p class="mt-1 text-muted-foreground">
                Otherwise the old address stops working as soon as the change is applied.
              </p>
            </div>
          </div>
          <p class="text-muted-foreground">
            Files and services on the server keep their names. Update anything that contains the old address yourself, such as APP_URL in the environment variables and login callbacks at other services.
          </p>
          <p v-if="isProduction" class="font-medium">
            This is a production site.
          </p>
        </div>

        <div class="space-y-3">
          <h3 class="text-sm font-medium">
            Other domains
          </h3>
          <p v-if="otherNames.length === 0" class="text-sm text-muted-foreground">
            None. Add www or another name people may type.
          </p>
          <div v-for="(entry, index) in otherNames" :key="entry.key" class="flex flex-wrap items-center gap-2">
            <Input
              v-model="entry.name"
              class="min-w-48 flex-1"
              placeholder="www.example.com"
              autocomplete="off"
              spellcheck="false"
              :aria-label="`Other domain ${index + 1}`"
            />
            <Select v-model="entry.mode">
              <SelectTrigger class="w-56" :aria-label="`What other domain ${index + 1} does`">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="serve">
                  Shows the site
                </SelectItem>
                <SelectItem value="redirect">
                  Redirects to the main domain
                </SelectItem>
              </SelectContent>
            </Select>
            <Button type="button" variant="ghost" size="icon" :aria-label="`Remove ${entry.name || 'this domain'}`" @click="otherNames.splice(index, 1)">
              <XIcon class="size-4" />
            </Button>
          </div>
          <Button type="button" variant="outline" size="sm" data-testid="add-domain" @click="otherNames.push({ key: nextKey++, name: '', mode: 'redirect' })">
            <PlusIcon class="mr-2 size-4" aria-hidden="true" />
            Add domain
          </Button>
        </div>

        <div class="space-y-3">
          <h3 class="text-sm font-medium">
            Page redirects
          </h3>
          <p class="text-sm text-muted-foreground">
            From an exact path on this site to another path or address.
          </p>
          <div v-for="(redirect, index) in redirects" :key="redirect.key" class="flex flex-wrap items-center gap-2">
            <Input v-model="redirect.from" class="min-w-40 flex-1 font-mono text-sm" placeholder="/old-page" :aria-label="`Redirect ${index + 1} from`" />
            <span class="text-sm text-muted-foreground" aria-hidden="true">to</span>
            <Input v-model="redirect.to" class="min-w-40 flex-1 font-mono text-sm" placeholder="/new-page" :aria-label="`Redirect ${index + 1} to`" />
            <Select :model-value="String(redirect.status)" @update:model-value="(value) => { redirect.status = value === '302' ? 302 : 301 }">
              <SelectTrigger class="w-40" :aria-label="`Redirect ${index + 1} type`">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="301">
                  Permanent (301)
                </SelectItem>
                <SelectItem value="302">
                  Temporary (302)
                </SelectItem>
              </SelectContent>
            </Select>
            <Button type="button" variant="ghost" size="icon" :aria-label="`Remove redirect from ${redirect.from || 'this path'}`" @click="redirects.splice(index, 1)">
              <XIcon class="size-4" />
            </Button>
          </div>
          <Button type="button" variant="outline" size="sm" data-testid="add-redirect" @click="redirects.push({ key: nextKey++, from: '', to: '', status: 301 })">
            <PlusIcon class="mr-2 size-4" aria-hidden="true" />
            Add redirect
          </Button>
        </div>

        <div v-if="nginxWasEdited" class="flex items-start gap-3 rounded-lg border p-4">
          <input id="replace-nginx" v-model="replaceNginxConfig" type="checkbox" class="mt-0.5 rounded border-input" data-testid="replace-nginx">
          <div>
            <Label for="replace-nginx">Replace my edited nginx config</Label>
            <p class="mt-1 text-sm text-muted-foreground">
              Copy your changes from Settings first. You can add them again afterwards.
            </p>
          </div>
        </div>

        <p v-if="error !== null" class="text-sm text-destructive" role="alert" data-testid="domains-error">
          {{ error }}
        </p>

        <div v-if="canEdit" class="flex gap-2">
          <Button type="submit" :disabled="normalizedDomain === '' || (nginxWasEdited && !replaceNginxConfig)" data-testid="save-domains">
            {{ isSaving || isApplying ? 'Applying…' : 'Save domains' }}
          </Button>
          <Button type="button" variant="outline" @click="reset">
            Reset
          </Button>
        </div>
      </fieldset>
    </form>
  </section>
</template>
