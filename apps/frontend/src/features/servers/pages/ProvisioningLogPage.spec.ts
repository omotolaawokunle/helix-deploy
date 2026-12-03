import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { ProvisioningChannelCallbacks } from '@/features/servers/composables/useProvisioningChannel'
import ProvisioningLogPage from '@/features/servers/pages/ProvisioningLogPage.vue'

const mocks = vi.hoisted(() => ({ fetchLog: vi.fn(), query: {} as Record<string, string> }))
let channel: ProvisioningChannelCallbacks = {}

vi.mock('vue-router', () => ({
  useRoute: () => ({ params: { id: 'server-1' }, query: mocks.query }),
  RouterLink: { template: '<a><slot /></a>' },
}))
vi.mock('@/features/servers/api', () => ({ fetchProvisioningLog: mocks.fetchLog }))
vi.mock('@/features/servers/stores/useServersStore', () => ({
  useServersStore: () => ({ getById: async () => ({ id: 'server-1', hostname: 'web-1' }) }),
}))
vi.mock('@/features/servers/composables/useProvisioningChannel', () => ({
  useProvisioningChannel: (_: string, callbacks: ProvisioningChannelCallbacks) => {
    channel = callbacks
  },
}))

const live = (lineId: string, line: string, runId = 'run-1') =>
  channel.onLogLine?.({ serverId: 'server-1', runId, lineId, line } as never)

async function open() {
  const wrapper = mount(ProvisioningLogPage)
  await flushPromises()

  return wrapper
}

describe('ProvisioningLogPage', () => {
  beforeEach(() => {
    mocks.query = { runId: 'run-1' }
    mocks.fetchLog.mockReset().mockResolvedValue({
      runId: 'run-1',
      status: 'running',
      lines: [{ id: '1', line: 'first' }, { id: '2', line: 'second' }],
    })
  })

  it('shows saved output, then live output, each line once', async () => {
    const wrapper = await open()
    live('2', 'second')
    live('3', 'third')
    live('4', 'of another run', 'run-2')
    channel.onSubscribed?.()
    await flushPromises()

    expect(wrapper.get('[data-testid="log-terminal"]').text()).toBe('firstsecondthird')
  })

  it('finds the latest run without a run ID', async () => {
    mocks.query = {}
    const wrapper = await open()

    expect(mocks.fetchLog).toHaveBeenCalledWith('server-1', null)
    expect(wrapper.text()).toContain('Run ID: run-1')
  })

  it('shows that a run failed', async () => {
    const wrapper = await open()
    channel.onFailed?.({ serverId: 'server-1', runId: 'run-2' } as never)
    await flushPromises()
    expect(wrapper.text()).not.toContain('Failed')

    channel.onFailed?.({ serverId: 'server-1', runId: 'run-1' } as never)
    await flushPromises()
    expect(wrapper.text()).toContain('Failed')
  })
})
