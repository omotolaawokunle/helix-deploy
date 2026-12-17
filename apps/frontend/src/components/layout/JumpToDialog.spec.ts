import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, h } from 'vue'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import JumpToDialog from '@/components/layout/JumpToDialog.vue'

const fetchOrgSites = vi.fn()
const fetchServers = vi.fn()
const fetchProjects = vi.fn()

vi.mock('@/features/sites/api', () => ({ fetchOrgSites: (...args: unknown[]) => fetchOrgSites(...args) }))
vi.mock('@/features/servers/api', () => ({ fetchServers: (...args: unknown[]) => fetchServers(...args) }))
vi.mock('@/features/projects/api', () => ({ fetchProjects: (...args: unknown[]) => fetchProjects(...args) }))
vi.mock('@/composables/useActiveOrg', () => ({
  useActiveOrg: () => ({ orgId: computed(() => 'org-1'), currentOrg: computed(() => null) }),
}))

let wrapper: VueWrapper | null = null

async function mountDialog() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/:path(.*)*', component: { render: () => h('div') } }],
  })
  await router.push('/dashboard')
  await router.isReady()

  wrapper = mount(JumpToDialog, { global: { plugins: [router] }, attachTo: document.body })

  return router
}

async function pressShortcut() {
  window.dispatchEvent(new KeyboardEvent('keydown', { key: 'k', metaKey: true }))
  await flushPromises()
}

describe('JumpToDialog', () => {
  beforeEach(() => {
    // jsdom has no scrollIntoView; the listbox calls it when an item is highlighted.
    Element.prototype.scrollIntoView = vi.fn()
    fetchOrgSites.mockResolvedValue([{ id: 's1', domain: 'acme.com', server: { hostname: 'web-1' } }])
    fetchServers.mockResolvedValue([{ id: 'v1', hostname: 'web-1', ipAddress: '10.0.0.1' }])
    fetchProjects.mockResolvedValue([{ id: 'p1', name: 'Billing' }])
  })

  afterEach(() => {
    wrapper?.unmount()
    wrapper = null
    vi.clearAllMocks()
  })

  it('opens with the keyboard shortcut and lists sites, servers and projects', async () => {
    await mountDialog()
    await pressShortcut()

    expect(fetchOrgSites).toHaveBeenCalledWith('org-1', { search: '', perPage: 5 })
    expect(document.body.textContent).toContain('acme.com')
    expect(document.body.textContent).toContain('10.0.0.1')
    expect(document.body.textContent).toContain('Billing')
  })

  it('goes to the chosen item and closes', async () => {
    const router = await mountDialog()
    await pressShortcut()

    const item = [...document.querySelectorAll<HTMLElement>('[data-slot="command-item"]')]
      .find(element => element.textContent?.includes('acme.com'))
    item?.click()
    await flushPromises()

    expect(router.currentRoute.value.path).toBe('/sites/s1')
    expect(document.querySelector('[data-slot="command-item"]')).toBeNull()
  })

  it('asks the API to match what is typed', async () => {
    await mountDialog()
    await pressShortcut()

    const input = document.querySelector<HTMLInputElement>('[data-testid="jump-to-input"]')!
    input.value = 'web'
    input.dispatchEvent(new Event('input'))
    await new Promise(resolve => setTimeout(resolve, 250))
    await flushPromises()

    expect(fetchServers).toHaveBeenLastCalledWith('org-1', { search: 'web', perPage: 5 })
    expect(fetchProjects).toHaveBeenLastCalledWith('org-1', { search: 'web', perPage: 5 })
  })

  it('ignores a slow answer to an older search', async () => {
    let answerFirst: (sites: unknown[]) => void = () => {}
    fetchOrgSites.mockImplementationOnce(() => new Promise((resolve) => { answerFirst = resolve }))
    await mountDialog()
    await pressShortcut()

    fetchOrgSites.mockResolvedValue([{ id: 's2', domain: 'newer.com' }])
    const input = document.querySelector<HTMLInputElement>('[data-testid="jump-to-input"]')!
    input.value = 'newer'
    input.dispatchEvent(new Event('input'))
    await new Promise(resolve => setTimeout(resolve, 250))
    await flushPromises()

    answerFirst([{ id: 's1', domain: 'older.com' }])
    await flushPromises()

    expect(document.body.textContent).toContain('newer.com')
    expect(document.body.textContent).not.toContain('older.com')
  })

  it('still shows what loaded when one list fails', async () => {
    fetchServers.mockRejectedValue(new Error('down'))
    await mountDialog()
    await pressShortcut()

    expect(document.body.textContent).toContain('acme.com')
    expect(document.body.textContent).toContain('Billing')
  })
})
