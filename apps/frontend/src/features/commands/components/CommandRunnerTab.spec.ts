import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import CommandRunnerTab from '@/features/commands/components/CommandRunnerTab.vue'

vi.mock('vue-sonner', () => ({
  toast: { error: vi.fn(), success: vi.fn(), message: vi.fn() },
}))

vi.mock('@/features/commands/api', () => ({
  fetchCommands: vi.fn().mockResolvedValue({ data: [], meta: { next_cursor: null } }),
  runCommand: vi.fn(),
  isCommandConfirmationRequired: vi.fn().mockReturnValue(false),
}))

describe('CommandRunnerTab', () => {
  it('leaves the production warning to the page banner, not a second one in the tab', async () => {
    const wrapper = mount(CommandRunnerTab, {
      props: { serverId: 'server-1', isProduction: true },
    })

    await flushPromises()

    expect(wrapper.find('[data-testid="production-warning-banner"]').exists()).toBe(false)
  })

  it('shows confirmation dialog before running on production', async () => {
    const wrapper = mount(CommandRunnerTab, {
      props: { serverId: 'server-1', isProduction: true },
      attachTo: document.body,
    })

    await flushPromises()

    const input = wrapper.get('[data-testid="command-input"]')
    await input.setValue('php artisan cache:clear')

    const runButton = wrapper.get('[data-testid="command-run-button"]')
    await runButton.trigger('click')
    await flushPromises()

    const dialog = document.body.querySelector('[data-testid="confirm-command-dialog"]')
    expect(dialog).toBeTruthy()
  })

  it('loads site history and fills the input from a preset without running it', async () => {
    const { fetchCommands, runCommand } = await import('@/features/commands/api')

    const wrapper = mount(CommandRunnerTab, {
      props: {
        serverId: 'server-1',
        siteId: 'site-1',
        isProduction: false,
        workingDirectoryLabel: '/var/www/app/current',
        presets: [{ label: 'migrate', command: 'php artisan migrate --force' }],
      },
    })

    await flushPromises()

    expect(fetchCommands).toHaveBeenCalledWith(
      { serverId: 'server-1', siteId: 'site-1' },
      expect.anything(),
    )
    expect(wrapper.get('[data-testid="command-working-directory"]').text()).toContain('/var/www/app/current')

    await wrapper.get('[data-testid="command-presets"] button').trigger('click')

    expect((wrapper.get('[data-testid="command-input"]').element as HTMLInputElement).value)
      .toBe('php artisan migrate --force')
    expect(runCommand).not.toHaveBeenCalled()
  })
})
