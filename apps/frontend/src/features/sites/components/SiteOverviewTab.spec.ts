import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import SiteOverviewTab from '@/features/sites/components/SiteOverviewTab.vue'
import type { Site } from '@/types'

vi.mock('vue-router', () => ({
  useRouter: () => ({ push: vi.fn() }),
  RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' },
}))
vi.mock('@/composables/useActiveOrg', async () => {
  const { ref } = await import('vue')

  return { useActiveOrg: () => ({ orgId: ref('org-1') }) }
})

function site(overrides: Partial<Site> = {}): Site {
  return {
    id: 'site-1',
    serverId: 'srv-1',
    domain: 'shop.acme.test',
    aliases: [],
    webroot: '/var/www/shop.acme.test/current/public',
    runtime: 'php',
    phpVersion: '8.3',
    status: 'active',
    deployBranch: 'main',
    autoDeployEnabled: true,
    enableSsl: true,
    sslStatus: 'active',
    sslExpiresAt: null,
    autoCreateDns: false,
    dnsStatus: null,
    repositoryUrl: 'https://github.com/acme/shop.git',
    can: { deploy: true, update: true, delete: true, renewSsl: true, runCommands: true },
    server: { id: 'srv-1', hostname: 'web-prod-01' },
    latestDeployment: {
      id: 'dep-9', type: 'deploy', status: 'failed', branch: 'main', commitHash: 'abcdef123456',
      commitMessage: 'Add discount rules', triggeredByName: 'Ada', createdAt: new Date().toISOString(), finishedAt: null,
    },
    ...overrides,
  } as Site
}

const stubs = { DeployNowModal: true }

describe('SiteOverviewTab', () => {
  it('shows what is live, links a failure to its reason, and offers Deploy now', () => {
    const wrapper = mount(SiteOverviewTab, { props: { site: site(), isProduction: true }, global: { stubs } })

    expect(wrapper.text()).toContain('Add discount rules')
    expect(wrapper.find('a[href="/deployments/dep-9"]').text()).toBe('See why it failed')
    expect(wrapper.find('[data-testid="overview-deploy-button"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('https://shop.acme.test')
    expect(wrapper.text()).toContain('web-prod-01')
  })

  it('hides Deploy now from users who may not deploy', () => {
    const wrapper = mount(SiteOverviewTab, {
      props: { site: site({ can: { deploy: false, update: false, delete: false, renewSsl: false, runCommands: false } }), isProduction: true },
      global: { stubs },
    })

    expect(wrapper.find('[data-testid="overview-deploy-button"]').exists()).toBe(false)
  })

  it('says when a site has never been deployed', () => {
    const wrapper = mount(SiteOverviewTab, { props: { site: site({ latestDeployment: null }), isProduction: false }, global: { stubs } })

    expect(wrapper.text()).toContain('Not deployed yet.')
  })
})
