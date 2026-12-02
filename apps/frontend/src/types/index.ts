export enum ServerStatus {
  Connecting = 'connecting',
  Active = 'active',
  Disconnected = 'disconnected',
  Maintenance = 'maintenance',
}

// These enums mirror the API's PHP enums (apps/api/app/Modules/*/Enums). Keep them in
// step: a value the API sends that is missing here silently fails every comparison.

/** App\Modules\Servers\Enums\ServerProvider */
export enum ServerProvider {
  Aws = 'aws',
  Hetzner = 'hetzner',
  DigitalOcean = 'digitalocean',
  Vultr = 'vultr',
  Generic = 'generic',
}

export enum ManagementMode {
  Managed = 'managed',
  Observe = 'observe',
}

/** App\Modules\Sites\Enums\Runtime: what a site runs on. */
export enum Runtime {
  Php = 'php',
  NodeJs = 'nodejs',
  Python = 'python',
  Go = 'go',
  Static = 'static',
  Docker = 'docker',
}

export type SiteBuildStrategy = 'on_server' | 'runner' | 'external' // external: API-only in v1 UI

export type SiteDeployMode = 'git' | 'docker'

export type DockerBuildMode = 'build' | 'pull'

export enum DeploymentStatus {
  Pending = 'pending',
  Building = 'building',
  Built = 'built',
  Running = 'running',
  Succeeded = 'success',
  Failed = 'failed',
  Cancelled = 'cancelled',
  AwaitingApproval = 'awaiting_approval',
}

/** App\Modules\Deployments\Enums\DeploymentType */
export enum DeploymentType {
  Deploy = 'deploy',
  Rollback = 'rollback',
}

/** App\Modules\Deployments\Enums\TriggerType */
export enum TriggerType {
  Manual = 'manual',
  Webhook = 'webhook',
  Api = 'api',
  Pipeline = 'pipeline',
  Automatic = 'automatic',
}

/** App\Modules\Credentials\Enums\CredentialType */
export enum CredentialType {
  SshPrivateKey = 'ssh_private_key',
  SshPassword = 'ssh_password',
  ApiToken = 'api_token',
  EnvVar = 'env_var',
  ServerSecret = 'server_secret',
  RegistryPassword = 'registry_password',
  GitProviderToken = 'git_provider_token',
  CloudProviderCredential = 'cloud_provider_credential',
  DnsProviderCredential = 'dns_provider_credential',
}

export enum TeamRole {
  Owner = 'owner',
  Admin = 'admin',
  Developer = 'developer',
  Viewer = 'viewer',
}

/** App\Modules\Daemons\Enums\DaemonStatus */
export enum DaemonStatus {
  Running = 'running',
  Stopped = 'stopped',
  Error = 'error',
}

export interface User {
  id: string
  name: string
  email: string
  emailVerifiedAt: string | null
  currentOrganizationId: string | null
  currentOrganization?: Organization | null
  timezone?: string
  createdAt: string
  updatedAt?: string
}

export interface Organization {
  id: string
  name: string
  slug: string
  createdAt: string
  updatedAt: string
}

export interface OrganizationMember {
  id: string
  organizationId: string
  userId: string
  role: TeamRole
  joinedAt: string
}

export interface Team {
  id: string
  organizationId: string
  name: string
  role: TeamRole
  createdAt: string
  updatedAt: string
}

export interface Project {
  id: string
  organizationId: string
  name: string
  slug: string
  description: string | null
  repositoryUrl: string | null
  createdAt: string
  updatedAt: string
}

/** App\Modules\Projects\Resources\EnvironmentResource */
export interface Environment {
  id: string
  projectId: string
  organizationId: string
  name: string
  label: string | null
  isProduction: boolean
  createdAt: string
  updatedAt: string
}

export interface ServerEnvironmentSummary {
  id: string
  name: string
  label: string | null
  isProduction: boolean
}

export interface ServerProjectSummary {
  id: string
  name: string
  description: string | null
}

export interface ServerHealthStatus {
  cpuPercent?: number
  memoryUsedPercent?: number
  memoryTotalMb?: number
  diskUsedPercent?: number
  diskTotalGb?: number
  lastCheckedAt?: string
  fingerprintVerified?: boolean
}

export interface ServerSslSummary {
  activeCount: number
  expiringSoonCount: number
  nearestExpiryAt: string | null
}

export type ServerConnectionType = 'ssh' | 'agent'

export interface ServerAgent {
  version: string | null
  hostname: string | null
  arch: string | null
  enrolledAt: string | null
}

export interface Server {
  id: string
  hostname: string
  ipAddress: string
  connectionType: ServerConnectionType
  hasSshKey: boolean
  /** Null until the agent is installed. Lists of servers leave it out. */
  agent?: ServerAgent | null
  sshPort: number
  sshUser: string
  provider: ServerProvider
  providerInstanceId: string | null
  region: string | null
  serverType: string | null
  os: string | null
  phpVersion: string | null
  nodeVersion: string | null
  status: ServerStatus
  managementMode: ManagementMode
  environment: ServerEnvironmentSummary | null
  project: ServerProjectSummary | null
  tags: string[]
  installedServices: string[]
  healthStatus: ServerHealthStatus | null
  sslSummary: ServerSslSummary | null
  createdAt: string
  updatedAt: string
}

export interface ServerGroup {
  id: string
  organizationId: string
  name: string
  description: string | null
  serversCount?: number
  serverIds?: string[]
  createdAt: string
  updatedAt: string
}

export type GitProviderType = 'github' | 'gitlab' | 'bitbucket'

export type DnsStatus = 'none' | 'pending' | 'active' | 'failed'
export type SslStatus = 'none' | 'pending' | 'active' | 'failed'
export type SslChallenge = 'http-01' | 'dns-01'

export interface SiteLatestDeployment {
  id: string
  type: string
  status: string
  branch: string | null
  commitHash: string | null
  commitMessage: string | null
  triggeredByName: string | null
  createdAt: string | null
  finishedAt: string | null
}

export interface SiteMaintenanceState {
  enabled: boolean
  message: string | null
  startedAt: string | null
  /** A change being applied on the server. */
  pending: 'on' | 'off' | null
  error: string | null
  /** Opens the real site; only for people who may deploy it. */
  previewUrl: string | null
}

export interface SiteRedirect {
  from: string
  to: string
  status: 301 | 302
}

export interface SiteDomainUpdate {
  status: 'applying' | 'failed'
  error: string | null
  /** 'nginx_edited' when saving would overwrite a config edited by hand. */
  code: string | null
  domain: string
  aliases: string[]
  redirectDomains: string[]
  redirects: SiteRedirect[]
}

export interface Site {
  id: string
  organizationId: string
  projectId: string | null
  serverId: string
  environmentId: string | null
  /** Site environment, or the server's when the site has none — what the API enforces. */
  isProduction: boolean
  /** What the current user may do, evaluated by the API's own policies. */
  can?: {
    deploy: boolean
    update: boolean
    delete: boolean
    renewSsl: boolean
    runCommands: boolean
  }
  /** Present on site lists and the site page (eager-loaded by the API). */
  server?: { id: string; hostname: string } | null
  /** The most recent deployment of any status; present on lists and the site page. */
  latestDeployment?: SiteLatestDeployment | null
  /** A push received mid-deploy, deployed automatically once the site is idle. */
  queuedDeploy?: {
    branch: string | null
    commitHash: string | null
    commitMessage: string | null
    queuedAt: string | null
  } | null
  name?: string
  domain: string
  webroot: string
  repositoryUrl: string | null
  repositoryProvider: GitProviderType | null
  gitCredentialConfigured: boolean
  /** False for Docker sites that pull a prebuilt image. */
  deploysFromRepository: boolean
  deployBranch: string
  autoDeployEnabled: boolean
  webhookUrl: string | null
  hasWebhookSecret: boolean
  preDeployScript: string | null
  postDeployScript: string | null
  preBuildScript: string | null
  buildStrategy: SiteBuildStrategy
  buildRunnerId: string | null
  runMigrations: boolean
  buildAssets: boolean
  healthCheckEnabled: boolean
  healthCheckPath: string
  /** Only acts on a failed health check, and not on Docker sites. */
  autoRollbackEnabled: boolean
  dockerImage: string | null
  dockerRegistry: string | null
  dockerComposePath: string | null
  deployMode: SiteDeployMode
  dockerBuildMode: DockerBuildMode | null
  composeProjectName: string | null
  resolvedComposeProjectName: string
  phpVersion: string | null
  pipelineId: string | null
  runtime: Runtime
  status: string
  autoCreateDns: boolean
  isApex: boolean
  projectDnsZoneId: string | null
  dnsZoneId: string | null
  dnsStatus: DnsStatus | null
  dnsProvider: string | null
  dnsRecordIds: string[]
  dnsError: string | null
  enableSsl: boolean
  sslStatus: SslStatus | null
  sslProvider: string | null
  sslError: string | null
  sslChallenge: SslChallenge | null
  sslExpiresAt: string | null
  sslCheckedAt: string | null
  /** A renewal someone asked for: running, or never picked up by a worker. */
  sslRenewal?: 'pending' | 'stalled' | null
  aliases: string[]
  /** Domains that send visitors to the main one. */
  redirectDomains: string[]
  redirects: SiteRedirect[]
  /** A domain change that is being applied, or why the last one was not. */
  domainUpdate: SiteDomainUpdate | null
  maintenance?: SiteMaintenanceState
  createdAt: string
  updatedAt: string
}

export interface EnvVarListItem {
  id: string
  key: string
  maskedValue: string
  isReference: boolean
  referencedCredentialId: string | null
  referencedCredentialLabel: string | null
  createdAt: string | null
  updatedAt: string | null
}

export type EnvVarPullPreviewStatus = 'loading' | 'ready' | 'failed'

export type EnvVarPullStrategy = 'add_new' | 'overwrite_changed' | 'mirror_server'

export interface EnvVarPullSkippedKey {
  key: string
  reason: string
}

export interface EnvVarPullPreview {
  status: EnvVarPullPreviewStatus
  serverFileExists: boolean
  new: string[]
  changed: string[]
  unchanged: string[]
  helixOnly: string[]
  skipped: EnvVarPullSkippedKey[]
  message?: string | null
}

export type NginxConfigStatus = 'loading' | 'ready' | 'failed'

export interface NginxConfig {
  siteId: string
  domain: string
  status: NginxConfigStatus
  config: string
  message?: string | null
  updatedAt: string | null
}

export interface CronJobRecord {
  id: string
  serverId: string
  organizationId: string
  expression: string
  command: string
  user: string
  active: boolean
  external: boolean
  siteId: string | null
  description: string
  lastRunAt: string | null
  createdAt: string
  updatedAt: string
}

export interface DaemonRecord {
  id: string
  serverId: string
  organizationId: string
  name: string
  command: string
  directory: string | null
  user: string
  processes: number
  status: DaemonStatus | string
  siteId: string | null
  createdAt: string
  updatedAt: string
}

export type CommandStatus = 'pending' | 'running' | 'completed' | 'cancelled' | 'failed'

export interface CommandRecord {
  id: string
  serverId: string
  userId: string
  command: string
  status: CommandStatus
  timeoutSeconds: number
  output: string | null
  exitCode: number | null
  executedAt: string | null
  startedAt: string | null
  finishedAt: string | null
  duration: number | null
  user?: {
    id: string
    name: string
    email: string
  }
}

export interface AuditLogEntry {
  id: string
  operation: string
  actor: {
    id: string
    name: string
    email: string
  } | null
  resourceType: string
  resourceId: string
  ipAddress: string | null
  requestId: string | null
  createdAt: string
  beforeState?: Record<string, unknown> | null
  afterState?: Record<string, unknown> | null
}

export interface OrganizationMemberRecord {
  id: string
  name: string
  email: string
  role: TeamRole
  joinedAt: string | null
}

export interface DeploymentStep {
  id: string
  deploymentId: string
  name: string
  order: number
  status: DeploymentStatus
  startedAt: string | null
  finishedAt: string | null
}

export interface Deployment {
  id: string
  organizationId: string
  siteId: string
  releaseId: string | null
  status: DeploymentStatus
  type: DeploymentType
  triggerType: TriggerType
  startedAt: string | null
  finishedAt: string | null
  createdAt: string
  updatedAt: string
  steps: DeploymentStep[]
}

export interface Release {
  id: string
  organizationId: string
  projectId: string
  version: string
  commitSha: string
  createdAt: string
  updatedAt: string
}

export interface CronJob {
  id: string
  organizationId: string
  siteId: string
  command: string
  expression: string
  enabled: boolean
  createdAt: string
  updatedAt: string
}

export interface Credential {
  id: string
  organizationId: string
  name: string
  type: CredentialType
  description: string | null
  createdAt: string
  updatedAt: string
}

export interface EnvVar {
  id: string
  organizationId: string
  siteId: string
  key: string
  valueMasked: boolean
  createdAt: string
  updatedAt: string
}

export interface AuditLog {
  id: string
  organizationId: string
  actorId: string
  action: string
  resourceType: string
  resourceId: string
  beforeState: Record<string, unknown> | null
  afterState: Record<string, unknown> | null
  createdAt: string
}

export interface InfrastructureEvent {
  id: string
  organizationId: string
  source: string
  level: 'info' | 'warning' | 'error'
  message: string
  metadata: Record<string, unknown> | null
  createdAt: string
}
