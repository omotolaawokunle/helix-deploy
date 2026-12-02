import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import RestoreBackupSheet from '@/features/databases/components/RestoreBackupSheet.vue'
import type { DatabaseBackup } from '@/features/databases/managementTypes'

const restoreMock = vi.fn()

vi.mock('vue-sonner', () => ({ toast: { error: vi.fn(), success: vi.fn() } }))
vi.mock('@/features/databases/managementApi', () => ({
  restoreBackup: (...args: unknown[]) => restoreMock(...args),
}))

const backup = {
  id: 'backup-1',
  serverName: 'db.example.test',
  engine: 'postgresql',
  database: 'My-App',
  createdAt: '2026-01-01T00:00:00Z',
} as DatabaseBackup

let wrapper: VueWrapper

const element = <T extends HTMLElement>(selector: string): T => document.body.querySelector<T>(selector)!

async function type(selector: string, value: string): Promise<void> {
  const input = element<HTMLInputElement>(selector)
  input.value = value
  input.dispatchEvent(new Event('input'))
  await flushPromises()
}

async function submit(): Promise<void> {
  element('#database-form').dispatchEvent(new Event('submit', { cancelable: true }))
  await flushPromises()
}

describe('RestoreBackupSheet', () => {
  beforeEach(async () => {
    restoreMock.mockReset().mockResolvedValue({})
    wrapper = mount(RestoreBackupSheet, {
      props: { open: false, serverId: 'server-1', backup, isProduction: true },
      attachTo: document.body,
    })
    await wrapper.setProps({ open: true })
    await flushPromises()
  })

  afterEach(() => wrapper.unmount())

  it('restores into a new database by default, with a name that is allowed', async () => {
    await submit()

    expect(restoreMock).toHaveBeenCalledWith('server-1', {
      backupId: 'backup-1',
      mode: 'new',
      database: 'my_app_restored',
    })
  })

  it('replaces a database only after its name is typed', async () => {
    element<HTMLInputElement>('[data-testid="restore-replace"]').click()
    await flushPromises()

    expect(element<HTMLInputElement>('#restore-database').value).toBe('My-App')
    expect(element<HTMLButtonElement>('[data-testid="database-form-submit"]').disabled).toBe(true)
    await submit()
    expect(restoreMock).not.toHaveBeenCalled()

    await type('[data-testid="restore-confirm"]', 'My-App')
    await submit()
    expect(restoreMock).toHaveBeenCalledWith('server-1', { backupId: 'backup-1', mode: 'replace', database: 'My-App' })
  })
})
