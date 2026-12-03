import { onUnmounted } from 'vue'
import { getEcho } from '@/lib/echo'
import {
  PROVISIONING_BROADCAST_EVENTS,
  privateServerProvisioningChannel,
  type ProvisioningCompletedPayload,
  type ProvisioningFailedPayload,
  type ProvisioningLogLinePayload,
} from '@/features/servers/types'

export interface ProvisioningChannelCallbacks {
  onLogLine?: (payload: ProvisioningLogLinePayload) => void
  onCompleted?: (payload: ProvisioningCompletedPayload) => void
  onFailed?: (payload: ProvisioningFailedPayload) => void
  /** Also after a lost connection. Lines sent before this did not arrive. */
  onSubscribed?: () => void
}

export function useProvisioningChannel(
  serverId: string,
  callbacks: ProvisioningChannelCallbacks,
): { channelName: string; disconnect: () => void } {
  const channelName = privateServerProvisioningChannel(serverId)
  const echo = getEcho()

  if (echo === undefined) {
    return {
      channelName,
      disconnect: (): void => undefined,
    }
  }

  const channel = echo.private(channelName)

  if (callbacks.onLogLine !== undefined) {
    channel.listen(`.${PROVISIONING_BROADCAST_EVENTS.logLine}`, (payload: unknown) => {
      callbacks.onLogLine?.(payload as ProvisioningLogLinePayload)
    })
  }

  if (callbacks.onCompleted !== undefined) {
    channel.listen(`.${PROVISIONING_BROADCAST_EVENTS.completed}`, (payload: unknown) => {
      callbacks.onCompleted?.(payload as ProvisioningCompletedPayload)
    })
  }

  if (callbacks.onFailed !== undefined) {
    channel.listen(`.${PROVISIONING_BROADCAST_EVENTS.failed}`, (payload: unknown) => {
      callbacks.onFailed?.(payload as ProvisioningFailedPayload)
    })
  }

  if (callbacks.onSubscribed !== undefined) {
    channel.subscribed(callbacks.onSubscribed)
  }

  const disconnect = (): void => {
    channel.stopListening(`.${PROVISIONING_BROADCAST_EVENTS.logLine}`)
    channel.stopListening(`.${PROVISIONING_BROADCAST_EVENTS.completed}`)
    channel.stopListening(`.${PROVISIONING_BROADCAST_EVENTS.failed}`)
    echo.leave(channelName)
  }

  onUnmounted(disconnect)

  return { channelName, disconnect }
}
