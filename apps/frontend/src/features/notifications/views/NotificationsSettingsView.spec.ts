import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'
import { toast } from 'vue-sonner'
import NotificationsSettingsView from '@/features/notifications/views/NotificationsSettingsView.vue'
import type { NotificationChannel } from '@/features/notifications/types'

const fetchMock = vi.fn()
const createMock = vi.fn()
const testMock = vi.fn()
const authStore = { isAdmin: true, user: { email: 'me@example.test' } }

vi.mock('vue-sonner', () => ({
  toast: { error: vi.fn(), success: vi.fn(), warning: vi.fn() },
}))

vi.mock('@/composables/useActiveOrg', () => ({
  useActiveOrg: () => ({ orgId: ref('org-1') }),
}))

vi.mock('@/features/auth/stores/useAuthStore', () => ({
  useAuthStore: () => authStore,
}))

vi.mock('@/features/notifications/api', () => ({
  fetchNotificationChannels: (...args: unknown[]) => fetchMock(...args),
  createNotificationChannel: (...args: unknown[]) => createMock(...args),
  updateNotificationChannel: vi.fn(),
  deleteNotificationChannel: vi.fn(),
  testNotificationChannel: (...args: unknown[]) => testMock(...args),
}))

const channel: NotificationChannel = {
  id: 'channel-1',
  organizationId: 'org-1',
  name: 'Ops',
  type: 'email',
  recipients: ['ops@example.test'],
  events: ['deployment.failed'],
  enabled: true,
  createdAt: null,
  updatedAt: null,
}

describe('NotificationsSettingsView', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    authStore.isAdmin = true
    fetchMock.mockResolvedValue([channel])
  })

  it('lists channels with who and what they cover', async () => {
    const wrapper = mount(NotificationsSettingsView)
    await flushPromises()

    const list = wrapper.get('[data-testid="notification-channels"]').text()
    expect(list).toContain('ops@example.test')
    expect(list).toContain('Deploy or rollback failed')
  })

  it('shows no actions to members who cannot manage channels', async () => {
    authStore.isAdmin = false
    const wrapper = mount(NotificationsSettingsView)
    await flushPromises()

    expect(wrapper.find('[data-testid="test-channel"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Add email channel')
  })

  it('warns instead of claiming success when the server only logs mail', async () => {
    testMock.mockResolvedValue({ delivered: false, message: 'No email was sent.' })
    const wrapper = mount(NotificationsSettingsView)
    await flushPromises()

    await wrapper.get('[data-testid="test-channel"]').trigger('click')
    await flushPromises()

    expect(toast.warning).toHaveBeenCalled()
    expect(toast.success).not.toHaveBeenCalled()
  })

  it('creates a channel from the empty state, pre-filled with your address', async () => {
    fetchMock.mockResolvedValue([])
    createMock.mockResolvedValue(channel)
    const wrapper = mount(NotificationsSettingsView, { attachTo: document.body })
    await flushPromises()

    await wrapper.get('[data-testid="notifications-empty"] button').trigger('click')
    await flushPromises()

    const recipients = document.querySelector<HTMLTextAreaElement>('#channel-recipients')!
    expect(recipients.value).toBe('me@example.test')
    recipients.value = 'me@example.test, ops@example.test\n'
    recipients.dispatchEvent(new Event('input'))
    await flushPromises()
    document.querySelector('#notification-channel-form')!.dispatchEvent(new Event('submit', { cancelable: true }))
    await flushPromises()

    expect(createMock).toHaveBeenCalledWith('org-1', {
      name: 'Deploy emails',
      type: 'email',
      recipients: ['me@example.test', 'ops@example.test'],
      events: ['deployment.failed', 'deployment.rolled_back', 'database.backup_failed'],
      enabled: true,
    })

    wrapper.unmount()
  })
})
