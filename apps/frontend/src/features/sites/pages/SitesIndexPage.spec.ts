import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'
import SitesIndexPage from '@/features/sites/pages/SitesIndexPage.vue'
import type { Site } from '@/types'

const fetchOrgSites = vi.fn()

vi.mock('@/features/sites/api', () => ({ fetchOrgSites: (...args: unknown[]) => fetchOrgSites(...args) }))
vi.mock('@/composables/useActiveOrg', () => ({ useActiveOrg: () => ({ orgId: ref('org-1') }) }))
vi.mock('vue-router', () => ({
  useRouter: () => ({ push: vi.fn() }),
  RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' },
}))

function site(overrides: Partial<Site> = {}): Site {
  return {
    id: 'site-1',
    domain: 'shop.acme.test',
    runtime: 'php',
    phpVersion: '8.3',
    status: 'active',
    isProduction: true,
    enableSsl: true,
    sslStatus: 'active',
    sslExpiresAt: null,
    server: { id: 'srv-1', hostname: 'web-prod-01' },
    latestDeployment: {
      id: 'dep-9', type: 'deploy', status: 'failed', branch: 'main', commitHash: 'abcdef123456',
      commitMessage: 'Add discount rules', triggeredByName: 'Ada', createdAt: new Date().toISOString(), finishedAt: null,
    },
    ...overrides,
  } as Site
}

describe('SitesIndexPage', () => {
  it('lists sites with their server and latest deployment, linking to the site', async () => {
    fetchOrgSites.mockResolvedValue([site(), site({ id: 'site-2', domain: 'docs.acme.test', latestDeployment: null })])

    const wrapper = mount(SitesIndexPage)
    await flushPromises()

    const rows = wrapper.findAll('[data-testid="sites-row"]')
    expect(rows).toHaveLength(2)
    expect(rows[0].text()).toContain('web-prod-01')
    expect(rows[0].text()).toContain('Add discount rules')
    expect(rows[0].find('a[href="/sites/site-1"]').exists()).toBe(true)
    expect(rows[1].text()).toContain('Not deployed yet')
  })

  it('explains where sites come from when there are none', async () => {
    fetchOrgSites.mockResolvedValue([])

    const wrapper = mount(SitesIndexPage)
    await flushPromises()

    expect(wrapper.find('[data-testid="sites-empty"]').text()).toContain('Sites are added to a server')
  })
})
