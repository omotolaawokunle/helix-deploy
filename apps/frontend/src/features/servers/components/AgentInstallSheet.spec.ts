import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createAgentInstallation, fetchServer, testServerConnection } from '@/features/servers/api'
import AgentInstallSheet from '@/features/servers/components/AgentInstallSheet.vue'
import { makeServer } from '@/features/servers/testing'
import { ServerStatus, type Server } from '@/types'

vi.mock('@/features/servers/api', () => ({
  createAgentInstallation: vi.fn(),
  fetchServer: vi.fn(),
  testServerConnection: vi.fn(),
}))

const START = new Date('2026-01-01T12:00:00Z')
const installation = { command: 'curl install.sh | sudo sh', expiresAt: '2026-01-01T12:30:00+00:00' }
const pending = makeServer({ connectionType: 'agent', hasSshKey: false, agent: null, status: ServerStatus.Connecting })

function installed(status: ServerStatus, enrolledAt = '2026-01-01T12:01:00+00:00'): Server {
  return { ...pending, status, agent: { version: '1.0.0', hostname: 'web-01', arch: 'amd64', enrolledAt } }
}

let wrapper: VueWrapper

async function open(server: Server = pending): Promise<void> {
  wrapper = mount(AgentInstallSheet, {
    props: { open: true, server, installation, allowRoot: true },
    attachTo: document.body,
  })
  await flushPromises()
}

async function nextPoll(answer?: Server): Promise<void> {
  if (answer !== undefined) {
    vi.mocked(fetchServer).mockResolvedValue(answer)
  }

  await vi.advanceTimersByTimeAsync(3000)
  await flushPromises()
}

function find<T extends HTMLElement>(testId: string): T | null {
  return document.body.querySelector<T>(`[data-testid="${testId}"]`)
}

function state(): string | undefined {
  return find('agent-install-status')?.dataset.state
}

describe('AgentInstallSheet', () => {
  beforeEach(() => {
    vi.useFakeTimers({ now: START })
    vi.resetAllMocks()
    vi.mocked(fetchServer).mockResolvedValue(pending)
  })

  afterEach(() => {
    wrapper.unmount()
    vi.useRealTimers()
  })

  it('follows the installation until the server is connected', async () => {
    await open()
    expect(find('agent-install-command')!.textContent).toBe(installation.command)
    await nextPoll()
    expect(state()).toBe('waiting')

    await nextPoll(installed(ServerStatus.Connecting))
    expect(state()).toBe('checking')
    expect(find('agent-install-command')).toBeNull()

    await nextPoll(installed(ServerStatus.Active))
    expect(state()).toBe('connected')
    expect(wrapper.emitted('updated')!.at(-1)).toEqual([installed(ServerStatus.Active)])

    await nextPoll()
    expect(fetchServer).toHaveBeenCalledTimes(3)
  })

  it('waits for the new agent when the server has one already', async () => {
    const before = installed(ServerStatus.Active, '2025-12-01T00:00:00+00:00')
    await open(before)
    await nextPoll(before)
    expect(state()).toBe('waiting')

    await nextPoll(installed(ServerStatus.Active))
    expect(state()).toBe('connected')
  })

  it('waits while a server still uses SSH', async () => {
    const ssh = makeServer({ agent: null })
    await open(ssh)
    await nextPoll(ssh)

    expect(state()).toBe('waiting')
  })

  it('replaces an expired command', async () => {
    const renewed = { command: 'new command', expiresAt: '2026-01-01T13:00:00+00:00' }
    vi.mocked(createAgentInstallation).mockResolvedValue(renewed)
    await open()
    vi.setSystemTime(new Date('2026-01-01T12:30:00Z'))
    await nextPoll()
    expect(state()).toBe('expired')

    find('agent-new-command')!.click()
    await flushPromises()

    expect(createAgentInstallation).toHaveBeenCalledWith(pending.id, true)
    expect(state()).toBe('waiting')
    expect(find('agent-install-command')!.textContent).toBe('new command')
  })

  it('can check again after a failure', async () => {
    await open()
    await nextPoll(installed(ServerStatus.Disconnected))
    expect(state()).toBe('failed')

    find('agent-check-again')!.click()
    await flushPromises()
    expect(testServerConnection).toHaveBeenCalledWith(pending.id)

    await nextPoll(installed(ServerStatus.Active))
    expect(state()).toBe('connected')
  })

  it('keeps trying when the status is not available', async () => {
    vi.mocked(fetchServer).mockRejectedValueOnce(new Error('offline'))
    await open()
    await nextPoll()
    expect(find('agent-install-status')!.textContent).toContain('Trying again')

    await nextPoll(installed(ServerStatus.Active))
    expect(state()).toBe('connected')
  })

  it('stops asking when it is closed, also during a request', async () => {
    let answer!: (server: Server) => void
    vi.mocked(fetchServer).mockReturnValue(new Promise(resolve => { answer = resolve }))
    await open()
    await nextPoll()

    await wrapper.setProps({ open: false })
    answer(installed(ServerStatus.Connecting))
    await nextPoll()

    expect(fetchServer).toHaveBeenCalledTimes(1)
    expect(wrapper.emitted('updated')).toBeUndefined()
  })
})
