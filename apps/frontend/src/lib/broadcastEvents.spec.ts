import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { EventFormatter } from 'laravel-echo'
import { useDeploymentChannel } from '@/features/deployments/composables/useDeploymentChannel'
import { useProvisioningChannel } from '@/features/servers/composables/useProvisioningChannel'
import { useSiteProvisioningChannel } from '@/features/sites/composables/useSiteProvisioningChannel'

vi.mock('vue', async importOriginal => ({ ...await importOriginal<typeof import('vue')>(), onUnmounted: vi.fn() }))

const formatter = new EventFormatter('App.Events')
const listening = new Set<string>()
const names: string[] = []

/** Remembers the names as they are sent, which Echo makes from what it is given. */
beforeEach(() => {
  listening.clear()
  names.length = 0
  const channel = {
    listen: (event: string) => {
      listening.add(formatter.format(event))

      return channel
    },
    stopListening: (event: string) => { listening.delete(formatter.format(event)) },
  }
  window.Echo = {
    private: (name: string) => {
      names.push(`private-${name}`)

      return channel
    },
    leave: vi.fn(),
    disconnect: vi.fn(),
  }
})

afterEach(() => { window.Echo = undefined })

const callback = vi.fn()

describe('broadcast events', () => {
  it('listens to the names that the API uses for a site', () => {
    const { disconnect } = useSiteProvisioningChannel('server-1', {
      onProvisioningStarted: callback,
      onCreated: callback,
      onProvisioningFailed: callback,
      onDnsSslStatusChanged: callback,
    })

    expect(names).toEqual(['private-server.server-1.sites'])
    expect([...listening]).toEqual([
      'site.provisioning.started',
      'site.created',
      'site.provisioning.failed',
      'site.dns_ssl.status_changed',
    ])

    disconnect()
    expect(listening.size).toBe(0)
  })

  it('listens to the names that the API uses for provisioning', () => {
    const { disconnect } = useProvisioningChannel('server-1', { onLogLine: callback, onCompleted: callback })

    expect(names).toEqual(['private-server.server-1.provisioning'])
    expect([...listening]).toEqual(['provisioning.log_line', 'provisioning.completed'])

    disconnect()
    expect(listening.size).toBe(0)
  })

  it('listens to the names that the API uses for a deployment', () => {
    const { disconnect } = useDeploymentChannel('deployment-1', { onStarted: callback, onLogLine: callback })

    expect(names).toEqual(['private-deployment.deployment-1'])
    expect([...listening]).toEqual(['deployment.started', 'deployment.log_line'])

    disconnect()
    expect(listening.size).toBe(0)
  })
})
