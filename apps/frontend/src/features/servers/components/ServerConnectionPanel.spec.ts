import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createAgentInstallation, deleteServerSshKey, revokeAgent } from '@/features/servers/api'
import ServerConnectionPanel from '@/features/servers/components/ServerConnectionPanel.vue'
import { makeServer } from '@/features/servers/testing'
import { ManagementMode, type Server } from '@/types'

vi.mock('@/features/servers/api', () => ({
  createAgentInstallation: vi.fn(),
  deleteServerSshKey: vi.fn(),
  revokeAgent: vi.fn(),
}))

const installation = { command: 'install', expiresAt: '2026-01-01T12:30:00+00:00' }
const agent = { version: '1.2.3', hostname: 'web-01', arch: 'amd64', enrolledAt: '2026-01-01T12:00:00+00:00' }

let wrapper: VueWrapper

function render(server: Partial<Server>, canManage = true): void {
  wrapper = mount(ServerConnectionPanel, {
    props: { server: makeServer(server), canManage },
    attachTo: document.body,
  })
}

function find<T extends HTMLElement>(testId: string): T | null {
  return document.body.querySelector<T>(`[data-testid="${testId}"]`)
}

async function click(testId: string): Promise<void> {
  find(testId)!.click()
  await flushPromises()
}

async function confirmHostname(): Promise<void> {
  const input = find<HTMLInputElement>('confirm-text-input')!
  input.value = 'web-01.example.test'
  input.dispatchEvent(new Event('input'))
  await flushPromises()
  await click('confirm-destructive-button')
}

describe('ServerConnectionPanel', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    vi.mocked(createAgentInstallation).mockResolvedValue(installation)
  })

  afterEach(() => wrapper.unmount())

  it('switches an SSH server, without root unless it is chosen', async () => {
    render({ agent: null })
    expect(wrapper.text()).toContain('deploy@10.0.0.1:22')
    expect(find('revoke-agent-button')).toBeNull()
    expect(find('delete-ssh-key-button')).toBeNull()

    await click('agent-install-button')
    await click('agent-create-command')
    expect(createAgentInstallation).toHaveBeenLastCalledWith('server-1', false)

    await click('agent-install-button')
    await click('agent-allow-root')
    await click('agent-create-command')
    expect(createAgentInstallation).toHaveBeenLastCalledWith('server-1', true)
    expect(wrapper.emitted('install')).toEqual([
      [{ installation, allowRoot: false }],
      [{ installation, allowRoot: true }],
    ])
  })

  it('does not offer root for a server that is only observed', async () => {
    render({ managementMode: ManagementMode.Observe })
    await click('agent-install-button')

    expect(find('agent-allow-root')).toBeNull()
  })

  it('shows why a command could not be created', async () => {
    vi.mocked(createAgentInstallation).mockRejectedValue({
      isAxiosError: true,
      response: { status: 422, data: { message: 'Agents are not set up on this panel.' } },
    })
    render({})
    await click('agent-install-button')
    await click('agent-create-command')

    expect(document.body.textContent).toContain('Agents are not set up on this panel.')
    expect(wrapper.emitted('install')).toBeUndefined()
  })

  it('offers a command while the agent is not installed', () => {
    render({ connectionType: 'agent', hasSshKey: false, agent: null })

    expect(find('agent-install-button')!.textContent).toContain('Get install command')
    expect(find('revoke-agent-button')).toBeNull()
  })

  it('revokes the agent and says that SSH is used again', async () => {
    render({ connectionType: 'agent', hasSshKey: true, agent })
    expect(wrapper.text()).toContain('1.2.3')
    expect(wrapper.text()).not.toContain('Fingerprint')

    await click('revoke-agent-button')
    expect(document.body.textContent).toContain('goes back to SSH')
    await confirmHostname()

    expect(revokeAgent).toHaveBeenCalledWith('server-1')
    expect(wrapper.emitted('changed')).toHaveLength(1)
  })

  it('warns when there is no key to go back to', async () => {
    render({ connectionType: 'agent', hasSshKey: false, agent })
    expect(find('delete-ssh-key-button')).toBeNull()

    await click('revoke-agent-button')
    expect(document.body.textContent).toContain('stays disconnected')
  })

  it('deletes the old SSH key', async () => {
    render({ connectionType: 'agent', hasSshKey: true, agent })
    await click('delete-ssh-key-button')
    await confirmHostname()

    expect(deleteServerSshKey).toHaveBeenCalledWith('server-1')
    expect(wrapper.emitted('changed')).toHaveLength(1)
  })

  it('has no buttons for members who cannot manage servers', () => {
    render({ connectionType: 'agent', hasSshKey: true, agent }, false)

    expect(wrapper.findAll('button')).toHaveLength(0)
  })
})
