import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import ProvisioningLogViewer from '@/features/servers/components/ProvisioningLogViewer.vue'

const failedStep = ['[redis] Starting...', '[redis] ERROR: [apt-update] failed', '[nginx] Starting...', '✓ nginx complete (3s)']

describe('ProvisioningLogViewer', () => {
  it.each([
    ['waits', [], {}, 'Waiting'],
    ['runs', ['[nginx] Starting...'], {}, 'Running'],
    ['is complete', ['[nginx] Starting...', '✓ nginx complete (3s)'], { isComplete: true }, 'Complete'],
    ['finished, but a step failed', failedStep, { isComplete: true }, 'Finished with errors'],
    ['stopped', ['[nginx] Starting...'], { isFailed: true }, 'Failed'],
  ])('shows that the run %s', (_, lines, props, label) => {
    const wrapper = mount(ProvisioningLogViewer, { props: { lines, ...props } })

    expect(wrapper.get('h2 + *').text()).toBe(label)
  })

  it('does not leave a step spinning after the run stopped', async () => {
    const wrapper = mount(ProvisioningLogViewer, { props: { lines: ['[nginx] Starting...'] } })
    expect(wrapper.find('button .animate-spin').exists()).toBe(true)

    await wrapper.setProps({ isFailed: true })

    expect(wrapper.find('.animate-spin').exists()).toBe(false)
  })
})
