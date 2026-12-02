import { ManagementMode, ServerProvider, ServerStatus, type Server } from '@/types'

/** A server for tests. */
export function makeServer(overrides: Partial<Server> = {}): Server {
  return {
    id: 'server-1',
    hostname: 'web-01.example.test',
    ipAddress: '10.0.0.1',
    connectionType: 'ssh',
    hasSshKey: true,
    sshPort: 22,
    sshUser: 'deploy',
    provider: ServerProvider.Generic,
    providerInstanceId: null,
    region: null,
    serverType: null,
    os: 'Ubuntu 24.04',
    phpVersion: '8.3',
    nodeVersion: null,
    status: ServerStatus.Active,
    managementMode: ManagementMode.Managed,
    environment: null,
    project: null,
    tags: [],
    installedServices: [],
    healthStatus: null,
    sslSummary: null,
    createdAt: '2026-01-01T00:00:00+00:00',
    updatedAt: '2026-01-01T00:00:00+00:00',
    ...overrides,
  }
}
