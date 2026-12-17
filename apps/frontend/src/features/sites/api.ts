import type { DatabaseBrowseResponse, DatabaseRowQueryParams, DatabaseTableRead } from '@/features/databases/types'
import { refreshQueryParam } from '@/lib/apiQueryParams'
import type { ServerServiceCredentialRecord } from '@/features/servers/types'
import { api } from '@/lib/axios'
import type { LogFetchResponse } from '@/features/logs/types'
import type { EnvVarListItem, EnvVarPullPreview, EnvVarPullStrategy, GitProviderType, NginxConfig, Site, SiteRedirect } from '@/types'

interface ResourceResponse<T> {
  data: T
}

interface CollectionResponse<T> {
  data: T[]
}

export interface CreateSitePayload {
  domain?: string
  subdomainPrefix?: string
  projectId?: string
  projectDnsZoneId?: string
  autoCreateDns?: boolean
  enableSsl?: boolean
  includeWwwAlias?: boolean
  sslChallenge?: 'http-01' | 'dns-01'
  runtime: string
  deployMode?: 'git' | 'docker'
  dockerBuildMode?: 'build' | 'pull'
  dockerImage?: string
  dockerRegistry?: string
  dockerComposePath?: string
  deployBranch?: string
  repositoryUrl?: string
  phpVersion?: string
  appPort?: number
}

export async function createSite(serverId: string, payload: CreateSitePayload): Promise<Site> {
  const response = await api.post<ResourceResponse<Site>>(
    `/api/v1/servers/${serverId}/sites`,
    payload,
  )

  return response.data.data
}

export async function fetchSite(siteId: string): Promise<Site> {
  const response = await api.get<ResourceResponse<Site>>(`/api/v1/sites/${siteId}`)

  return response.data.data
}

export interface GitProviderConnection {
  provider: GitProviderType
  label: string | null
  configuredAt: string | null
  lastUsedAt: string | null
}

export interface GitRepositoryOption {
  id: string
  name: string
  fullName: string
  cloneUrl: string
  defaultBranch: string
  isPrivate: boolean
}

export interface GitBranchOption {
  name: string
  isDefault: boolean
}

export async function fetchGitProviders(organizationId: string): Promise<GitProviderConnection[]> {
  const response = await api.get<CollectionResponse<GitProviderConnection>>(
    `/api/v1/organizations/${organizationId}/git-providers`,
  )

  return response.data.data
}

export async function storeGitProviderToken(
  organizationId: string,
  payload: { provider: GitProviderType; token: string; email?: string },
): Promise<void> {
  await api.post(`/api/v1/organizations/${organizationId}/git-providers`, payload)
}

export async function deleteGitProviderToken(
  organizationId: string,
  provider: GitProviderType,
): Promise<void> {
  await api.delete(`/api/v1/organizations/${organizationId}/git-providers/${provider}`)
}

export async function fetchGitRepositories(
  organizationId: string,
  provider: GitProviderType,
): Promise<GitRepositoryOption[]> {
  const response = await api.get<CollectionResponse<GitRepositoryOption>>(
    `/api/v1/organizations/${organizationId}/git-providers/${provider}/repositories`,
  )

  return response.data.data
}

export async function fetchGitBranches(
  organizationId: string,
  provider: GitProviderType,
  owner: string,
  repo: string,
): Promise<GitBranchOption[]> {
  const response = await api.get<CollectionResponse<GitBranchOption>>(
    `/api/v1/organizations/${organizationId}/git-providers/${provider}/repositories/${owner}/${repo}/branches`,
  )

  return response.data.data
}

export async function updateSite(
  siteId: string,
  payload: Partial<Pick<
    Site,
    | 'deployBranch'
    | 'autoDeployEnabled'
    | 'preDeployScript'
    | 'postDeployScript'
    | 'preBuildScript'
    | 'buildStrategy'
    | 'buildRunnerId'
    | 'runMigrations'
    | 'buildAssets'
    | 'healthCheckEnabled'
    | 'healthCheckPath'
    | 'autoRollbackEnabled'
    | 'dockerImage'
    | 'dockerRegistry'
    | 'dockerComposePath'
    | 'deployMode'
    | 'dockerBuildMode'
    | 'composeProjectName'
    | 'pipelineId'
    | 'repositoryUrl'
    | 'repositoryProvider'
    | 'phpVersion'
  >>,
): Promise<{ site: Site; webhookSecret?: string }> {
  const response = await api.patch<ResourceResponse<Site> & { webhookSecret?: string }>(
    `/api/v1/sites/${siteId}`,
    payload,
  )

  return {
    site: response.data.data,
    webhookSecret: response.data.webhookSecret,
  }
}

/** Queued: follow `maintenance.pending` on the site. */
export async function updateSiteMaintenance(
  siteId: string,
  payload: { enabled: boolean; message?: string },
): Promise<Site> {
  const response = await api.put<ResourceResponse<Site>>(`/api/v1/sites/${siteId}/maintenance`, payload)

  return response.data.data
}

export interface SiteDomainsPayload {
  domain: string
  aliases: string[]
  redirectDomains: string[]
  redirects: SiteRedirect[]
  replaceNginxConfig: boolean
}

/** Queued: the response still has the current domains, with the change in `domainUpdate`. */
export async function updateSiteDomains(siteId: string, payload: SiteDomainsPayload): Promise<Site> {
  const response = await api.put<ResourceResponse<Site>>(`/api/v1/sites/${siteId}/domains`, payload)

  return response.data.data
}

export interface ClaimSitePayload {
  repositoryUrl: string
  repositoryProvider: GitProviderType
  deployBranch: string
  autoDeployEnabled?: boolean
}

export async function claimSite(
  siteId: string,
  payload: ClaimSitePayload,
): Promise<{ site: Site; webhookSecret?: string }> {
  const response = await api.post<ResourceResponse<Site> & { webhookSecret?: string }>(
    `/api/v1/sites/${siteId}/claim`,
    payload,
  )

  return {
    site: response.data.data,
    webhookSecret: response.data.webhookSecret,
  }
}

export interface RotateSiteWebhookSecretResponse {
  webhookSecret: string
  webhookUrl: string | null
}

export async function rotateSiteWebhookSecret(siteId: string): Promise<RotateSiteWebhookSecretResponse> {
  const response = await api.post<ResourceResponse<RotateSiteWebhookSecretResponse>>(
    `/api/v1/sites/${siteId}/webhook-secret/rotate`,
  )

  return response.data.data
}

export async function deleteSite(siteId: string): Promise<void> {
  await api.delete(`/api/v1/sites/${siteId}`)
}

export type LaravelWorkerType = 'horizon' | 'queue' | 'reverb'

export async function setupLaravelWorkers(
  siteId: string,
  workerType: LaravelWorkerType,
): Promise<{ message: string }> {
  const response = await api.post<{ message: string }>(
    `/api/v1/sites/${siteId}/laravel-workers`,
    { workerType },
  )

  return response.data
}

export async function fetchServerSites(serverId: string): Promise<Site[]> {
  const response = await api.get<CollectionResponse<Site>>(`/api/v1/servers/${serverId}/sites`, {
    params: { per_page: 100 },
  })

  return response.data.data
}

/**
 * Every site in the organization, with its server and latest deployment.
 * `search` matches the domain.
 */
export async function fetchOrgSites(
  organizationId: string,
  options: { search?: string, perPage?: number } = {},
): Promise<Site[]> {
  const search = options.search?.trim()
  const response = await api.get<CollectionResponse<Site>>(
    `/api/v1/organizations/${organizationId}/sites`,
    { params: { per_page: options.perPage ?? 100, ...(search ? { search } : {}) } },
  )

  return response.data.data
}

export async function fetchEnvVars(siteId: string): Promise<EnvVarListItem[]> {
  const response = await api.get<CollectionResponse<EnvVarListItem>>(
    `/api/v1/sites/${siteId}/env-vars`,
  )

  return response.data.data
}

export async function fetchLinkableCredentials(siteId: string): Promise<ServerServiceCredentialRecord[]> {
  const response = await api.get<CollectionResponse<ServerServiceCredentialRecord>>(
    `/api/v1/sites/${siteId}/linkable-credentials`,
  )

  return response.data.data
}

export async function createEnvVar(
  siteId: string,
  payload: { key: string; value?: string; referencedCredentialId?: string },
): Promise<EnvVarListItem> {
  const response = await api.post<ResourceResponse<EnvVarListItem>>(
    `/api/v1/sites/${siteId}/env-vars`,
    payload,
  )

  return response.data.data
}

export async function updateEnvVar(
  siteId: string,
  credentialId: string,
  payload: { value: string },
): Promise<EnvVarListItem> {
  const response = await api.patch<ResourceResponse<EnvVarListItem>>(
    `/api/v1/sites/${siteId}/env-vars/${credentialId}`,
    payload,
  )

  return response.data.data
}

export async function deleteEnvVar(siteId: string, credentialId: string): Promise<void> {
  await api.delete(`/api/v1/sites/${siteId}/env-vars/${credentialId}`)
}

export async function revealEnvVar(
  siteId: string,
  credentialId: string,
): Promise<{ id: string; key: string; value: string }> {
  const response = await api.get<ResourceResponse<{ id: string; key: string; value: string }>>(
    `/api/v1/sites/${siteId}/env-vars/${credentialId}/reveal`,
  )

  return response.data.data
}

export interface EnvVarValue {
  key: string
  value: string
}

/** Every value that can be edited as text. Linked variables are left out. */
export async function fetchEnvVarValues(siteId: string): Promise<EnvVarValue[]> {
  const response = await api.get<CollectionResponse<EnvVarValue>>(`/api/v1/sites/${siteId}/env-vars/bulk`)

  return response.data.data
}

/** Applies all the changes, or none of them. */
export async function saveEnvVarChanges(
  siteId: string,
  changes: { set: EnvVarValue[], delete: string[] },
): Promise<{ created: string[], updated: string[], deleted: string[], unchanged: string[] }> {
  const response = await api.post<ResourceResponse<{
    created: string[]
    updated: string[]
    deleted: string[]
    unchanged: string[]
  }>>(`/api/v1/sites/${siteId}/env-vars/bulk`, changes)

  return response.data.data
}

export async function syncEnvVars(siteId: string): Promise<void> {
  await api.post(`/api/v1/sites/${siteId}/env-vars/sync`)
}

export async function fetchEnvVarsPullPreview(
  siteId: string,
  options?: { refresh?: boolean },
): Promise<EnvVarPullPreview> {
  const response = await api.get<ResourceResponse<EnvVarPullPreview>>(
    `/api/v1/sites/${siteId}/env-vars/pull`,
    {
      params: {
        refresh: options?.refresh === true ? 1 : undefined,
      },
    },
  )

  return response.data.data
}

export async function applyEnvVarsPull(
  siteId: string,
  payload: { strategy: EnvVarPullStrategy },
): Promise<void> {
  await api.post(`/api/v1/sites/${siteId}/env-vars/pull`, payload)
}

export async function fetchSiteDatabaseTables(
  siteId: string,
  options?: { refresh?: boolean },
): Promise<DatabaseBrowseResponse> {
  const response = await api.get<ResourceResponse<DatabaseBrowseResponse>>(
    `/api/v1/sites/${siteId}/database/tables`,
    { params: { refresh: refreshQueryParam(options?.refresh) } },
  )

  return response.data.data
}

export async function readSiteDatabaseTable(
  siteId: string,
  table: string,
  read: DatabaseTableRead,
  options?: { refresh?: boolean } & DatabaseRowQueryParams,
): Promise<DatabaseBrowseResponse> {
  const response = await api.get<ResourceResponse<DatabaseBrowseResponse>>(
    `/api/v1/sites/${siteId}/database/tables/${encodeURIComponent(table)}/${read === 'rows' ? 'rows' : `rows/${read}`}`,
    {
      params: {
        page: options?.page ?? 1,
        limit: options?.limit ?? 50,
        filter: options?.filter ?? [],
        schema: options?.schema ?? undefined,
        column: options?.column,
        sort: options?.sort?.column,
        direction: options?.sort?.direction,
        refresh: refreshQueryParam(options?.refresh),
      },
    },
  )

  return response.data.data
}

export async function fetchNginxConfig(
  siteId: string,
  options?: { refresh?: boolean },
): Promise<NginxConfig> {
  const response = await api.get<ResourceResponse<NginxConfig>>(
    `/api/v1/sites/${siteId}/nginx-config`,
    {
      params: {
        refresh: refreshQueryParam(options?.refresh),
      },
    },
  )

  return response.data.data
}

export async function saveNginxConfig(siteId: string, config: string): Promise<NginxConfig> {
  const response = await api.put<ResourceResponse<NginxConfig>>(
    `/api/v1/sites/${siteId}/nginx-config`,
    { config },
  )

  return response.data.data
}

export async function fetchSiteLogs(
  siteId: string,
  options: {
    lines?: number
    refresh?: boolean
  },
): Promise<LogFetchResponse> {
  const response = await api.get<ResourceResponse<LogFetchResponse>>(`/api/v1/sites/${siteId}/logs`, {
    params: {
      lines: options.lines,
      refresh: options.refresh === true ? 1 : undefined,
    },
  })

  return response.data.data
}
