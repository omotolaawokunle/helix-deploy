import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'
import { useOrganizationChannel } from '@/composables/useOrganizationChannel'

const listeners = new Map<string, (payload: unknown) => void>()

vi.mock('@/lib/echo', () => {
  const channel = {
    listen: (event: string, callback: (payload: unknown) => void) => {
      listeners.set(event, callback)

      return channel
    },
    stopListening: () => channel,
  }
  const echo = { private: () => channel, leave: vi.fn() }

  return { getEcho: () => echo, initEcho: () => echo }
})

describe('useOrganizationChannel', () => {
  it('reports that a server was not deleted', () => {
    const onServerDeletionFailed = vi.fn()
    mount({
      setup: () => {
        useOrganizationChannel(ref('org-1'), { onServerDeletionFailed })

        return () => null
      },
    })

    // The name that the API sends, with the dot for events without a namespace.
    const payload = { serverId: 'server-1', hostname: 'web-1', reason: 'It still has sites.' }
    listeners.get('.server.deletion_failed')?.(payload)

    expect(onServerDeletionFailed).toHaveBeenCalledWith(payload)
  })
})
