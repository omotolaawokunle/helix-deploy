import { api } from '@/lib/axios'
import type { CommandRecord } from '@/types'
import type { CursorPaginatedResponse } from '@/features/deployments/types'
interface ResourceResponse<T> {
  data: T
}

export interface RunCommandQueuedResponse {
  data: CommandRecord
  message: string
  status: 'queued'
}

export interface CommandConfirmationRequired {
  status: 'confirmation_required'
  reason: string
  warningType: string
}

/**
 * Where commands run: server-wide (SSH user's home), or in a site's current release.
 */
export type CommandTarget = { serverId: string; siteId?: string | null }

function commandsPath(target: CommandTarget): string {
  return target.siteId
    ? `/api/v1/sites/${target.siteId}/commands`
    : `/api/v1/servers/${target.serverId}/commands`
}

export async function fetchCommands(
  target: CommandTarget,
  params?: { cursor?: string; per_page?: number },
): Promise<CursorPaginatedResponse<CommandRecord>> {
  const response = await api.get<CursorPaginatedResponse<CommandRecord>>(
    commandsPath(target),
    { params },
  )

  return response.data
}

export async function runCommand(
  target: CommandTarget,
  payload: { command: string; confirmed?: boolean; timeout?: number },
): Promise<RunCommandQueuedResponse | CommandConfirmationRequired> {
  const response = await api.post<RunCommandQueuedResponse | CommandConfirmationRequired>(
    commandsPath(target),
    payload,
  )

  return response.data
}

export async function cancelCommand(commandId: string): Promise<CommandRecord> {
  const response = await api.post<ResourceResponse<CommandRecord>>(
    `/api/v1/commands/${commandId}/cancel`,
  )

  return response.data.data
}

export function isCommandConfirmationRequired(
  result: RunCommandQueuedResponse | CommandConfirmationRequired,
): result is CommandConfirmationRequired {
  return 'status' in result && result.status === 'confirmation_required'
}

export function isCommandQueued(
  result: RunCommandQueuedResponse | CommandConfirmationRequired,
): result is RunCommandQueuedResponse {
  return 'data' in result && result.status === 'queued'
}
