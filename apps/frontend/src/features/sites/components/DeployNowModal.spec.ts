import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { afterEach, describe, expect, it } from 'vitest'
import DeployNowModal from '@/features/sites/components/DeployNowModal.vue'
import { Runtime, type Site } from '@/types'

const site = {
  id: 'site-1',
  domain: 'app.example.test',
  deployBranch: 'main',
  deploysFromRepository: true,
  autoDeployEnabled: true,
  runtime: Runtime.Php,
  buildStrategy: 'on_server',
} as Site

let wrapper: VueWrapper

function open(props: Record<string, unknown> = {}): void {
  wrapper = mount(DeployNowModal, {
    props: { open: true, site, isProduction: false, ...props },
    attachTo: document.body,
  })
}

function find<T extends HTMLElement>(testId: string): T | null {
  return document.body.querySelector<T>(`[data-testid="${testId}"]`)
}

async function type(testId: string, value: string): Promise<void> {
  const input = find<HTMLInputElement>(testId)!
  input.value = value
  input.dispatchEvent(new Event('input'))
  await flushPromises()
}

describe('DeployNowModal', () => {
  afterEach(() => wrapper.unmount())

  it('deploys the branch by default', async () => {
    open()
    await flushPromises()
    find('deploy-submit')!.click()

    expect(wrapper.emitted('submit')).toEqual([[{ branch: 'main' }]])
  })

  it('opens on the commit being redeployed and sends only the commit', async () => {
    open({ initialCommit: 'deadbeef' })
    await flushPromises()

    expect(find<HTMLInputElement>('deploy-commit-input')!.value).toBe('deadbeef')
    expect(find('deploy-revision-notes')!.textContent).toContain('the next push to main will replace this release')

    find('deploy-submit')!.click()
    expect(wrapper.emitted('submit')).toEqual([[{ commit: 'deadbeef' }]])
  })

  it('does not submit something that is not a commit hash', async () => {
    open({ initialCommit: 'deadbeef' })
    await flushPromises()
    await type('deploy-commit-input', 'main')

    expect(find<HTMLButtonElement>('deploy-submit')!.disabled).toBe(true)
  })

  it('offers no revision choice for prebuilt images', async () => {
    open({ site: { ...site, deploysFromRepository: false } })
    await flushPromises()

    expect(find('deploy-revision-select')).toBeNull()
  })
})
