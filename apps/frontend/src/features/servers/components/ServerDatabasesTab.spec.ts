import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter, type Router } from 'vue-router'
import ServerDatabasesTab from '@/features/servers/components/ServerDatabasesTab.vue'

const services = vi.fn()
const rows = vi.fn()
const tables = vi.fn()

vi.mock('vue-sonner', () => ({ toast: { error: vi.fn(), success: vi.fn() } }))
vi.mock('@/composables/useServerDatabasesChannel', () => ({ useServerDatabasesChannel: vi.fn() }))
vi.mock('@/features/servers/api', () => ({
  fetchServerServices: () => services(),
  fetchServerDatabases: async () => ({ status: 'ready', databases: ['shop', 'postgres'] }),
  fetchServerDatabaseTables: (...args: unknown[]) => tables(...args),
  readServerDatabaseTable: (...args: unknown[]) => rows(...args),
}))
vi.mock('@/features/databases/managementApi', () => ({
  MAX_LISTED_BACKUPS: 100,
  fetchDatabaseOperations: async () => [],
  fetchServerBackups: async () => [
    { id: 'b1', engine: 'postgresql', database: 'shop', status: 'succeeded', createdAt: new Date().toISOString() },
  ],
  fetchDatabaseUsers: async () => [
    { id: 'u1', engine: 'postgresql', username: 'shop_app', database: 'shop' },
    { id: 'u2', engine: 'postgresql', username: 'metabase', database: 'postgres' },
  ],
}))

let router: Router
let wrapper: VueWrapper

async function open(query = ''): Promise<void> {
  router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: { template: '<div />' } }] })
  await router.push(`/?tab=databases${query}`)
  wrapper = mount(ServerDatabasesTab, {
    props: { serverId: 'server-1', canManage: true },
    global: { plugins: [router] },
    attachTo: document.body,
  })
  await flushPromises()
}

async function follow(text: string): Promise<void> {
  await wrapper.findAll('a').find(link => link.text().startsWith(text))!.trigger('click')
  await flushPromises()
}

describe('ServerDatabasesTab', () => {
  beforeEach(() => {
    services.mockReset().mockResolvedValue([{ key: 'postgresql', installed: true }])
    tables.mockReset().mockResolvedValue({
      status: 'ready',
      tableDetails: [{ name: 'orders', schema: 'public', isView: false, rowEstimate: 1200, sizeBytes: 32768 }],
    })
    rows.mockReset().mockResolvedValue({ status: 'ready', columnDetails: [], rows: [], filters: [] })
  })
  afterEach(() => wrapper.unmount())

  it('opens a database, then a table, and keeps both in the URL', async () => {
    await open()
    const list = wrapper.get('[data-testid="database-list"]').text()
    expect(list).toContain('now')
    expect(list).toContain('Never')

    await follow('shop')
    expect(router.currentRoute.value.query).toEqual({ tab: 'databases', database: 'shop' })

    await follow('orders')
    expect(router.currentRoute.value.query).toMatchObject({ database: 'shop', table: 'orders' })
    expect(rows).toHaveBeenCalledWith('server-1', 'shop', 'orders', 'rows', expect.objectContaining({ engine: 'postgresql', schema: null, page: 1 }))

    router.back()
    await vi.waitFor(() => expect(wrapper.find('[data-testid="tables-overview"]').exists()).toBe(true))
  })

  it('opens what a link points to', async () => {
    await open('&database=shop&table=orders')

    expect(rows).toHaveBeenCalledOnce()
    expect(wrapper.get('a[aria-current="page"]').text()).toContain('orders')
  })

  it('keeps tables with the same name in different schemas apart', async () => {
    const table = { name: 'orders', isView: false, rowEstimate: 1, sizeBytes: null }
    tables.mockResolvedValue({ status: 'ready', tableDetails: [{ ...table, schema: 'public' }, { ...table, schema: 'sales' }] })
    await open('&database=shop&schema=sales&table=orders')

    expect(wrapper.findAll('[data-testid="schema-heading"]').map(heading => heading.text())).toEqual(['public', 'sales'])
    expect(rows).toHaveBeenCalledWith('server-1', 'shop', 'orders', 'rows', expect.objectContaining({ schema: 'sales' }))
    const links = wrapper.findAll('[data-testid="table-nav"] a')
    expect(links.map(link => link.attributes('aria-current'))).toEqual([undefined, 'page'])

    await links[0].trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query).toEqual({ tab: 'databases', database: 'shop', table: 'orders' })
    expect(rows).toHaveBeenLastCalledWith('server-1', 'shop', 'orders', 'rows', expect.objectContaining({ schema: null }))
  })

  it('shows the users of the open database only', async () => {
    await open('&database=shop&view=users')

    expect(wrapper.get('[data-testid="database-users"]').text()).toContain('shop_app')
    expect(wrapper.text()).not.toContain('metabase')
  })

  it('explains a server without a database engine, but not before it knows', async () => {
    let answer: (value: unknown) => void = () => {}
    services.mockReturnValue(new Promise((resolve) => {
      answer = resolve
    }))
    await open()
    expect(wrapper.find('[data-testid="no-database-engine"]').exists()).toBe(false)

    answer([{ key: 'postgresql', installed: false }])
    await flushPromises()
    expect(wrapper.find('[data-testid="no-database-engine"]').exists()).toBe(true)
  })

  it('offers a retry when the services cannot be loaded', async () => {
    services.mockRejectedValueOnce(new Error('offline'))
    await open()
    expect(wrapper.get('[role="alert"]').text()).toContain('Unable to check')

    await wrapper.get('[role="alert"] button').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="database-list"]').exists()).toBe(true)
  })
})
