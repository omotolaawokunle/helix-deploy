import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { ref } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { registerServer } from '@/features/servers/api'
import AddServerModal from '@/features/servers/components/AddServerModal.vue'
import { makeServer } from '@/features/servers/testing'

vi.mock('@/composables/useActiveOrg', () => ({ useActiveOrg: () => ({ orgId: ref('org-1') }) }))
vi.mock('@/features/servers/api', () => ({
  fetchProjectEnvironments: vi.fn(async () => []),
  fetchProjects: vi.fn(async () => []),
  fetchServer: vi.fn(),
  fetchServers: vi.fn(async () => []),
  registerServer: vi.fn(),
}))

const agentInstallation = { command: 'install', expiresAt: '2026-01-01T12:30:00+00:00' }
const server = makeServer({ connectionType: 'agent' })

let wrapper: VueWrapper

function find<T extends HTMLElement>(selector: string): T | null {
  return document.body.querySelector<T>(selector)
}

async function click(selector: string): Promise<void> {
  find(selector)!.click()
  await flushPromises()
}

async function submit(): Promise<void> {
  const button = [...document.body.querySelectorAll('button')]
    .find(entry => ['Register server', 'Import server'].includes(entry.textContent!.trim()))!
  button.click()
  await flushPromises()
}

describe('AddServerModal', () => {
  beforeEach(async () => {
    setActivePinia(createPinia())
    vi.mocked(registerServer).mockReset().mockResolvedValue({ server, publicKey: null, agentInstallation })
    wrapper = mount(AddServerModal, { props: { open: true }, attachTo: document.body })
    await flushPromises()
  })

  afterEach(() => wrapper.unmount())

  it('registers a server that will be provisioned through the agent', async () => {
    await click('[data-testid="auth-method-agent"]')
    expect(find('#ssh-port')).toBeNull()
    expect(find('#agent-user')).toBeNull()
    await submit()

    expect(registerServer).toHaveBeenCalledWith('org-1', expect.objectContaining({
      authMethod: 'agent',
      sshPort: undefined,
      sshUser: 'root',
    }))
    expect(wrapper.emitted('registered')).toEqual([
      [{ server, publicKey: null, sshUser: 'root', agentInstallation }],
    ])
  })

  it('does not ask for root when the server is already set up', async () => {
    await click('[data-testid="auth-method-agent"]')
    await click('[data-testid="agent-will-provision"]')
    expect(find('#agent-user')).not.toBeNull()
    await submit()

    expect(registerServer).toHaveBeenCalledWith('org-1', expect.objectContaining({ sshUser: 'deploy' }))
  })

  it('never asks for root in observe mode', async () => {
    await click('[data-testid="auth-method-agent"]')
    const importTab = [...document.body.querySelectorAll<HTMLElement>('[role="tab"]')]
      .find(entry => entry.textContent!.includes('Import existing'))!
    importTab.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, button: 0 }))
    await flushPromises()
    await click('[data-testid="agent-will-provision"]')
    await click('input[type="radio"][value="observe"]')
    expect(find('[data-testid="agent-will-provision"]')).toBeNull()
    await submit()

    expect(registerServer).toHaveBeenCalledWith('org-1', expect.objectContaining({
      authMethod: 'agent',
      managementMode: 'observe',
      sshUser: 'deploy',
    }))
  })

  it('still sends the SSH details for a key', async () => {
    await submit()

    expect(registerServer).toHaveBeenCalledWith('org-1', expect.objectContaining({
      authMethod: 'generate',
      sshPort: 22,
      sshUser: 'deploy',
    }))
  })

  it('shows why the panel refused', async () => {
    vi.mocked(registerServer).mockRejectedValue({
      isAxiosError: true,
      response: { status: 422, data: { message: 'Agents are not set up on this panel.' } },
    })
    await click('[data-testid="auth-method-agent"]')
    await submit()

    expect(document.body.textContent).toContain('Agents are not set up on this panel.')
    expect(wrapper.emitted('registered')).toBeUndefined()
  })
})
