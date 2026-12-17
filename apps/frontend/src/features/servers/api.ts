import type { DatabaseBrowseResponse, DatabaseRowQueryParams, DatabaseTableRead } from '@/features/databases/types'
import { refreshQueryParam } from '@/lib/apiQueryParams'
import type { LogFetchResponse, ServerLogType } from '@/features/logs/types'
import { api } from '@/lib/axios'
import type { Server, ServerGroup } from '@/types'
import type {
  AgentInstallation,
  EnvironmentOption,
  InstalledServiceRecord,
  ProjectOption,
  ProvisioningLog,
  ProvisionServerPayload,
  ProvisionServerResponse,
  RegisterServerPayload,
  ServerRegistrationResponse,
  ServerServiceCredentialRecord,
  ServerSslOverview,
} from '@/features/servers/types'

interface PaginatedResponse<T> {
  data: T[]
}

interface ResourceResponse<T> {
  data: T
}

export interface FetchServersOptions {
  tags?: string[]
  serverGroupId?: string
  projectId?: string
  /** Matches hostname, IP address, SSH user, region and server type. */
  search?: string
  perPage?: number
}

export type CloudProviderType = 'hetzner' | 'digitalocean' | 'aws'

export interface CloudProviderConnection {
  provider: CloudProviderType
  label: string
  configured: boolean
}

export interface CloudInstance {
  id: string
  name: string
  ipAddress: string | null
  region: string | null
  serverType: string | null
  status: string
  os: string | null
}

interface CollectionResponse<T> {
  data: T[]
}

export async function fetchCloudProviders(organizationId: string): Promise<CloudProviderConnection[]> {
  const response = await api.get<CollectionResponse<CloudProviderConnection>>(
    `/api/v1/organizations/${organizationId}/cloud-providers`,
  )

  return response.data.data
}

export async function storeCloudProviderCredential(
  organizationId: string,
  payload:
    | { provider: 'hetzner' | 'digitalocean'; token: string }
    | { provider: 'aws'; accessKeyId: string; secretAccessKey: string; region: string },
): Promise<void> {
  await api.post(`/api/v1/organizations/${organizationId}/cloud-providers`, payload)
}

export async function deleteCloudProviderCredential(
  organizationId: string,
  provider: CloudProviderType,
): Promise<void> {
  await api.delete(`/api/v1/organizations/${organizationId}/cloud-providers/${provider}`)
}

export async function fetchCloudInstances(
  organizationId: string,
  provider: CloudProviderType,
): Promise<CloudInstance[]> {
  const response = await api.get<CollectionResponse<CloudInstance>>(
    `/api/v1/organizations/${organizationId}/cloud-providers/${provider}/instances`,
  )

  return response.data.data
}

export async function fetchServers(
  organizationId: string,
  options: FetchServersOptions = {},
): Promise<Server[]> {
  const params: Record<string, string | number | string[]> = { per_page: options.perPage ?? 100 }
  const search = options.search?.trim()

  if (search) {
    params.search = search
  }

  if (options.tags !== undefined && options.tags.length > 0) {
    params['filter[tags]'] = options.tags.join(',')
  }

  if (options.serverGroupId !== undefined) {
    params['filter[server_group_id]'] = options.serverGroupId
  }

  if (options.projectId !== undefined) {
    params['filter[project_id]'] = options.projectId
  }

  const response = await api.get<PaginatedResponse<Server>>(
    `/api/v1/organizations/${organizationId}/servers`,
    { params },
  )

  return response.data.data
}

export async function deleteServer(serverId: string): Promise<void> {
  await api.delete(`/api/v1/servers/${serverId}`)
}

export async function fetchServer(serverId: string): Promise<Server> {
  const response = await api.get<ResourceResponse<Server>>(`/api/v1/servers/${serverId}`)

  return response.data.data
}

/** Also for a server that uses SSH. It changes to the agent once the command has run. */
export async function createAgentInstallation(serverId: string, allowRoot: boolean): Promise<AgentInstallation> {
  const response = await api.post<ResourceResponse<AgentInstallation>>(
    `/api/v1/servers/${serverId}/agent`,
    { allowRoot },
  )

  return response.data.data
}

export async function revokeAgent(serverId: string): Promise<void> {
  await api.delete(`/api/v1/servers/${serverId}/agent`)
}

export async function deleteServerSshKey(serverId: string): Promise<void> {
  await api.delete(`/api/v1/servers/${serverId}/ssh-key`)
}

export interface UpdateServerPayload {
  name?: string
  projectId?: string | null
  environmentId?: string | null
  tags?: string[]
}

export async function updateServer(serverId: string, payload: UpdateServerPayload): Promise<Server> {
  const response = await api.patch<ResourceResponse<Server>>(`/api/v1/servers/${serverId}`, payload)

  return response.data.data
}

export async function registerServer(
  organizationId: string,
  payload: RegisterServerPayload,
): Promise<ServerRegistrationResponse> {
  const response = await api.post<ResourceResponse<ServerRegistrationResponse>>(
    `/api/v1/organizations/${organizationId}/servers`,
    payload,
  )

  return response.data.data
}

export async function testServerConnection(serverId: string): Promise<void> {
  await api.post(`/api/v1/servers/${serverId}/test-connection`)
}

export async function provisionServer(
  serverId: string,
  payload: ProvisionServerPayload,
): Promise<ProvisionServerResponse> {
  const response = await api.post<ProvisionServerResponse>(
    `/api/v1/servers/${serverId}/provision`,
    payload,
  )

  return response.data
}

/** The latest run if no run is given. */
export async function fetchProvisioningLog(serverId: string, runId: string | null): Promise<ProvisioningLog> {
  const response = await api.get<{ data: ProvisioningLog }>(
    `/api/v1/servers/${serverId}/provisioning-logs`,
    { params: runId === null ? {} : { runId } },
  )

  return response.data.data
}

export async function fetchProjects(organizationId: string): Promise<ProjectOption[]> {
  const response = await api.get<PaginatedResponse<ProjectOption>>(
    `/api/v1/organizations/${organizationId}/projects`,
    { params: { per_page: 100 } },
  )

  return response.data.data
}

export async function fetchProjectEnvironments(projectId: string): Promise<EnvironmentOption[]> {
  const response = await api.get<PaginatedResponse<EnvironmentOption>>(
    `/api/v1/projects/${projectId}/environments`,
    { params: { per_page: 100 } },
  )

  return response.data.data
}

export interface CreateServerGroupPayload {
  name: string
  description?: string | null
}

export interface UpdateServerGroupPayload {
  name?: string
  description?: string | null
}

export async function fetchServerGroups(organizationId: string): Promise<ServerGroup[]> {
  const response = await api.get<PaginatedResponse<ServerGroup>>(
    `/api/v1/organizations/${organizationId}/server-groups`,
    { params: { per_page: 100 } },
  )

  return response.data.data
}

export async function fetchServerGroup(serverGroupId: string): Promise<ServerGroup> {
  const response = await api.get<ServerGroup>(`/api/v1/server-groups/${serverGroupId}`)

  return response.data
}

export async function createServerGroup(
  organizationId: string,
  payload: CreateServerGroupPayload,
): Promise<ServerGroup> {
  const response = await api.post<ServerGroup>(
    `/api/v1/organizations/${organizationId}/server-groups`,
    payload,
  )

  return response.data
}

export async function updateServerGroup(
  serverGroupId: string,
  payload: UpdateServerGroupPayload,
): Promise<ServerGroup> {
  const response = await api.patch<ServerGroup>(
    `/api/v1/server-groups/${serverGroupId}`,
    payload,
  )

  return response.data
}

export async function deleteServerGroup(serverGroupId: string): Promise<void> {
  await api.delete(`/api/v1/server-groups/${serverGroupId}`)
}

export async function syncServerGroupServers(
  serverGroupId: string,
  serverIds: string[],
): Promise<ServerGroup> {
  const response = await api.put<ServerGroup>(
    `/api/v1/server-groups/${serverGroupId}/servers`,
    { serverIds },
  )

  return response.data
}

export async function fetchServerServices(serverId: string): Promise<InstalledServiceRecord[]> {
  const response = await api.get<CollectionResponse<InstalledServiceRecord>>(
    `/api/v1/servers/${serverId}/services`,
  )

  return response.data.data
}

export async function syncServerServiceStatuses(serverId: string): Promise<void> {
  await api.post(`/api/v1/servers/${serverId}/services/sync-status`)
}

export async function startServerService(serverId: string, serviceKey: string): Promise<void> {
  await api.post(`/api/v1/servers/${serverId}/services/${serviceKey}/start`)
}

export async function stopServerService(serverId: string, serviceKey: string): Promise<void> {
  await api.post(`/api/v1/servers/${serverId}/services/${serviceKey}/stop`)
}

export async function restartServerService(serverId: string, serviceKey: string): Promise<void> {
  await api.post(`/api/v1/servers/${serverId}/services/${serviceKey}/restart`)
}

export async function fetchServerServiceCredentials(
  serverId: string,
): Promise<ServerServiceCredentialRecord[]> {
  const response = await api.get<CollectionResponse<ServerServiceCredentialRecord>>(
    `/api/v1/servers/${serverId}/service-credentials`,
  )

  return response.data.data
}

export async function revealServerServiceCredential(
  serverId: string,
  credentialId: string,
): Promise<string> {
  const response = await api.post<ResourceResponse<{ id: string; name: string; value: string }>>(
    `/api/v1/servers/${serverId}/service-credentials/${credentialId}/reveal`,
  )

  return response.data.data.value
}

export async function fetchServerDatabases(
  serverId: string,
  params: { engine: 'postgresql' | 'mysql'; refresh?: boolean },
): Promise<DatabaseBrowseResponse> {
  const response = await api.get<ResourceResponse<DatabaseBrowseResponse>>(
    `/api/v1/servers/${serverId}/databases`,
    { params: { engine: params.engine, refresh: refreshQueryParam(params.refresh) } },
  )

  return response.data.data
}

export async function fetchServerDatabaseTables(
  serverId: string,
  database: string,
  params: { engine: 'postgresql' | 'mysql'; refresh?: boolean },
): Promise<DatabaseBrowseResponse> {
  const response = await api.get<ResourceResponse<DatabaseBrowseResponse>>(
    `/api/v1/servers/${serverId}/databases/${encodeURIComponent(database)}/tables`,
    { params: { engine: params.engine, refresh: refreshQueryParam(params.refresh) } },
  )

  return response.data.data
}

export async function readServerDatabaseTable(
  serverId: string,
  database: string,
  table: string,
  read: DatabaseTableRead,
  params: { engine: 'postgresql' | 'mysql'; refresh?: boolean } & DatabaseRowQueryParams,
): Promise<DatabaseBrowseResponse> {
  const response = await api.get<ResourceResponse<DatabaseBrowseResponse>>(
    `/api/v1/servers/${serverId}/databases/${encodeURIComponent(database)}/tables/${encodeURIComponent(table)}/${read === 'rows' ? 'rows' : `rows/${read}`}`,
    {
      params: {
        engine: params.engine,
        page: params.page ?? 1,
        limit: params.limit ?? 50,
        filter: params.filter ?? [],
        schema: params.schema ?? undefined,
        column: params.column,
        sort: params.sort?.column,
        direction: params.sort?.direction,
        refresh: refreshQueryParam(params.refresh),
      },
    },
  )

  return response.data.data
}

export async function fetchServerSslCertificates(serverId: string): Promise<ServerSslOverview> {
  const response = await api.get<ResourceResponse<ServerSslOverview>>(
    `/api/v1/servers/${serverId}/ssl-certificates`,
  )

  return response.data.data
}

export async function syncServerSslCertificates(serverId: string): Promise<void> {
  await api.post(`/api/v1/servers/${serverId}/ssl-certificates/sync`)
}

export async function adoptServerSslCertificates(serverId: string): Promise<void> {
  await api.post(`/api/v1/servers/${serverId}/ssl-certificates/adopt`)
}

export async function renewServerSslCertificates(serverId: string): Promise<void> {
  await api.post(`/api/v1/servers/${serverId}/ssl-certificates/renew`)
}

export async function fetchServerLogs(
  serverId: string,
  options: {
    type: ServerLogType
    lines?: number
    refresh?: boolean
  },
): Promise<LogFetchResponse> {
  const response = await api.get<ResourceResponse<LogFetchResponse>>(
    `/api/v1/servers/${serverId}/logs`,
    {
      params: {
        type: options.type,
        lines: options.lines,
        refresh: options.refresh === true ? 1 : undefined,
      },
    },
  )

  return response.data.data
}
