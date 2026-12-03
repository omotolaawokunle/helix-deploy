import type { Environment, Project } from '@/types'

export type ServerAuthMethod = 'generate' | 'import' | 'agent'

/** A command that installs the agent. It works once, until it expires. */
export interface AgentInstallation {
  command: string
  expiresAt: string
}

export interface RegisterServerPayload {
  name: string
  hostname: string
  ipAddress: string
  /** Left out for a server that uses the agent. */
  sshPort?: number
  /** With the agent, the user that commands run as. */
  sshUser: string
  provider: string
  managementMode: string
  authMethod: ServerAuthMethod
  privateKey?: string
  projectId?: string
  environmentId?: string
  region?: string | null
  serverType?: string | null
  providerInstanceId?: string | null
  os?: string | null
  tags?: string[]
}

export interface ServerRegistrationResponse {
  server: import('@/types').Server
  publicKey: string | null
  agentInstallation: AgentInstallation | null
}

export interface ProvisionServerPayload {
  scripts: string[]
  options?: {
    phpVersion?: string
    nodeVersion?: number
    postgresqlVersion?: string
    mysqlVersion?: string
    pythonVersion?: string
    redisPassword?: string
  }
}

export interface ProvisionServerResponse {
  jobId: string
  channel: string
}

export interface ProjectOption extends Pick<Project, 'id' | 'name'> {
  description?: string | null
}

export interface EnvironmentOption extends Pick<Environment, 'id' | 'name'> {
  label?: string | null
  isProduction?: boolean
}

export interface ServerSslCertificateRow {
  siteId: string
  domain: string
  sslStatus: string
  sslExpiresAt: string | null
  sslCheckedAt: string | null
  sslError?: string | null
  sslRenewal?: 'pending' | 'stalled' | null
  daysUntilExpiry: number | null
}

export interface ServerSslOverview {
  hasCertbot: boolean
  activeCertificateCount: number
  expiringSoonCount: number
  nearestExpiryAt: string | null
  syncQueued: boolean
  certificates: ServerSslCertificateRow[]
}

export const PROVISIONING_SCRIPTS = [
  'create-deploy-user',
  'nginx',
  'php',
  'mysql',
  'postgresql',
  'redis',
  'nodejs',
  'python',
  'go',
  'supervisor',
  'docker',
  'certbot',
] as const

export type ProvisioningScript = (typeof PROVISIONING_SCRIPTS)[number]

export const PROVISIONING_BROADCAST_EVENTS = {
  logLine: 'provisioning.log_line',
  completed: 'provisioning.completed',
  failed: 'provisioning.failed',
} as const

export type ProvisioningBroadcastEventName =
  (typeof PROVISIONING_BROADCAST_EVENTS)[keyof typeof PROVISIONING_BROADCAST_EVENTS]

export function privateServerProvisioningChannel(serverId: string): string {
  return `server.${serverId}.provisioning`
}

export interface ProvisioningLogLinePayload {
  serverId: string
  runId: string
  line: string
  lineId: string
}

export interface ProvisioningFailedPayload {
  serverId: string
  runId: string
}

export interface ProvisioningLog {
  runId: string | null
  status: 'waiting' | 'running' | 'completed' | 'failed'
  lines: { id: string, line: string }[]
}

export interface ProvisioningCompletedPayload {
  serverId: string
  runId: string
  installedServices: string[]
}

export interface ProvisionTemplate {
  id: string
  label: string
  scripts: ProvisioningScript[]
  phpVersion?: string
  nodeVersion?: number
}

export const PROVISION_TEMPLATES: ProvisionTemplate[] = [
  {
    id: 'laravel',
    label: 'Laravel Stack',
    scripts: ['nginx', 'php', 'mysql', 'redis', 'supervisor', 'certbot'],
    phpVersion: '8.3',
  },
  {
    id: 'node-api',
    label: 'Node API Stack',
    scripts: ['nginx', 'nodejs', 'postgresql', 'redis'],
    nodeVersion: 20,
  },
  {
    id: 'worker',
    label: 'Worker Stack',
    scripts: ['supervisor', 'redis', 'python'],
  },
]

export const SCRIPT_ESTIMATED_MINUTES: Record<ProvisioningScript, number> = {
  'create-deploy-user': 2,
  nginx: 3,
  php: 4,
  mysql: 4,
  postgresql: 4,
  redis: 2,
  nodejs: 3,
  python: 3,
  go: 2,
  supervisor: 2,
  docker: 5,
  certbot: 2,
}

export const PHP_VERSIONS = ['8.1', '8.2', '8.3', '8.4'] as const
export const NODE_VERSIONS = [18, 20, 22, 24] as const

export type ServiceRuntimeStatus = 'running' | 'stopped' | 'failed' | 'unknown'

export interface InstalledServiceRecord {
  key: string
  label: string
  installed: boolean
  status: ServiceRuntimeStatus
  statusCheckedAt: string | null
  controllable: boolean
  version: string | null
}

export interface ServerServiceCredentialRecord {
  id: string
  name: string
  serviceKey: string
  label: string
  createdAt: string | null
}
