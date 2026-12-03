import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import EnvVarsBulkSheet from '@/features/sites/components/EnvVarsBulkSheet.vue'
import type { EnvVarListItem } from '@/types'

const fetchEnvVarValuesMock = vi.fn()
const saveEnvVarChangesMock = vi.fn()

vi.mock('vue-sonner', () => ({
  toast: { error: vi.fn(), success: vi.fn() },
}))

vi.mock('@/features/sites/api', () => ({
  fetchEnvVarValues: (...args: unknown[]) => fetchEnvVarValuesMock(...args),
  saveEnvVarChanges: (...args: unknown[]) => saveEnvVarChangesMock(...args),
}))

function item(key: string, isReference = false): EnvVarListItem {
  return {
    id: key,
    key,
    maskedValue: '••••••••',
    isReference,
    referencedCredentialId: isReference ? 'cred' : null,
    referencedCredentialLabel: null,
    createdAt: null,
    updatedAt: null,
  }
}

function element<T extends HTMLElement>(testId: string): T {
  return document.body.querySelector(`[data-testid="${testId}"]`) as T
}

async function type(value: string): Promise<void> {
  const textarea = element<HTMLTextAreaElement>('env-var-bulk-text')
  textarea.value = value
  textarea.dispatchEvent(new Event('input'))
  await flushPromises()
}

async function press(text: string): Promise<void> {
  const button = [...document.body.querySelectorAll('button')].find(item => item.textContent?.trim() === text)
  button?.click()
  await flushPromises()
}

describe('EnvVarsBulkSheet', () => {
  let wrapper: VueWrapper

  async function open(mode: 'edit' | 'import'): Promise<void> {
    wrapper = mount(EnvVarsBulkSheet, {
      props: {
        'siteId': 'site-1',
        'envVars': [item('APP_ENV'), item('APP_KEY'), item('DB_PASSWORD', true)],
        mode,
        'open': true,
        'onUpdate:open': (value: boolean) => wrapper.setProps({ open: value }),
      },
      attachTo: document.body,
    })
    await flushPromises()
  }

  beforeEach(() => {
    vi.clearAllMocks()
    fetchEnvVarValuesMock.mockResolvedValue([
      { key: 'APP_ENV', value: 'production' },
      { key: 'APP_KEY', value: 'a "b" $c' },
    ])
    saveEnvVarChangesMock.mockResolvedValue({ created: ['NEW'], updated: [], deleted: [], unchanged: [] })
  })

  afterEach(() => {
    wrapper.unmount()
  })

  it('opens with every value, and has nothing to save', async () => {
    await open('edit')

    expect(element<HTMLTextAreaElement>('env-var-bulk-text').value).toBe('APP_ENV=production\nAPP_KEY=\'a "b" $c\'\n')
    expect(element<HTMLButtonElement>('env-var-bulk-save').disabled).toBe(true)
    expect(element('env-var-bulk-sheet').textContent).toContain('DB_PASSWORD')
  })

  it('updates existing variables, adds new ones, and leaves the rest alone', async () => {
    await open('edit')
    await type('APP_ENV=staging\nAPP_KEY=\'a "b" $c\'\nNEW=1')
    expect(element('env-var-bulk-summary').textContent).toMatch(/^Add 1\s*NEW\s*Change 1\s*APP_ENV$/)

    element('env-var-bulk-save').click()
    await flushPromises()

    expect(saveEnvVarChangesMock).toHaveBeenCalledWith('site-1', {
      set: [{ key: 'NEW', value: '1' }, { key: 'APP_ENV', value: 'staging' }],
      delete: [],
    })
  })

  it('deletes the variables that are taken out, and says so before saving', async () => {
    await open('edit')
    await type('APP_ENV=staging\nNEW="two\nlines"')

    expect(element('env-var-bulk-summary').textContent).toMatch(/Delete 1\s*APP_KEY/)
    expect(element('env-var-bulk-save').textContent).toContain('Save and delete 1')
    element('env-var-bulk-save').click()
    await flushPromises()

    expect(saveEnvVarChangesMock).toHaveBeenCalledWith('site-1', {
      set: [{ key: 'NEW', value: 'two\nlines' }, { key: 'APP_ENV', value: 'staging' }],
      delete: ['APP_KEY'],
    })
    expect(wrapper.emitted('saved')).toHaveLength(1)
    expect(wrapper.props('open')).toBe(false)
  })

  it('does not save text that it cannot read, or a value for a linked variable', async () => {
    await open('edit')
    await type('APP_ENV=production\nAPP_KEY\nDB_PASSWORD=x')

    const problems = element('env-var-bulk-problems').textContent
    expect(problems).toContain('Line 2')
    expect(problems).toContain('Line 3')
    expect(element<HTMLButtonElement>('env-var-bulk-save').disabled).toBe(true)
  })

  it('keeps the text when saving fails', async () => {
    saveEnvVarChangesMock.mockRejectedValue(new Error('no'))
    await open('edit')
    await type('APP_ENV=staging\nAPP_KEY=x')
    element('env-var-bulk-save').click()
    await flushPromises()

    expect(wrapper.props('open')).toBe(true)
    expect(element<HTMLTextAreaElement>('env-var-bulk-text').value).toBe('APP_ENV=staging\nAPP_KEY=x')
  })

  it('does not throw away changes without asking', async () => {
    await open('edit')
    await type('APP_ENV=staging')
    await press('Cancel')
    expect(wrapper.props('open')).toBe(true)

    await press('Keep editing')
    expect(element<HTMLTextAreaElement>('env-var-bulk-text').value).toBe('APP_ENV=staging')

    await press('Cancel')
    await press('Discard changes')
    expect(wrapper.props('open')).toBe(false)
    expect(saveEnvVarChangesMock).not.toHaveBeenCalled()
  })

  it('offers to try again, and no editor, when the values cannot be loaded', async () => {
    fetchEnvVarValuesMock.mockRejectedValueOnce(new Error('no'))
    await open('edit')
    expect(element('env-var-bulk-text')).toBeNull()
    expect(element<HTMLButtonElement>('env-var-bulk-save').disabled).toBe(true)

    await press('Try again')
    expect(element('env-var-bulk-text')).not.toBeNull()
  })

  it('imports without reading values or deleting anything, and keeps links', async () => {
    await open('import')
    await type('APP_ENV=staging\nNEW=1\nDB_PASSWORD=x')
    expect(element('env-var-bulk-summary').textContent).toMatch(/Add 1\s*NEW\s*Replace 1\s*APP_ENV/)

    element('env-var-bulk-save').click()
    await flushPromises()

    expect(fetchEnvVarValuesMock).not.toHaveBeenCalled()
    expect(saveEnvVarChangesMock).toHaveBeenCalledWith('site-1', {
      set: [{ key: 'NEW', value: '1' }, { key: 'APP_ENV', value: 'staging' }],
      delete: [],
    })
  })
})
