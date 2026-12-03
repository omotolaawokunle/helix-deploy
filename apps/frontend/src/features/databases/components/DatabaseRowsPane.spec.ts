import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import DatabaseRowsPane from '@/features/databases/components/DatabaseRowsPane.vue'
import type { DatabaseBrowseResponse, DatabaseRowQueryParams } from '@/features/databases/types'

vi.mock('vue-sonner', () => ({ toast: { error: vi.fn(), success: vi.fn() } }))

const fetchRows = vi.fn<(query: DatabaseRowQueryParams, refresh: boolean) => Promise<DatabaseBrowseResponse>>()
const fetchOther = vi.fn<(read: string, query: DatabaseRowQueryParams, refresh: boolean) => Promise<DatabaseBrowseResponse>>()

function page(fields: Partial<DatabaseBrowseResponse> = {}): DatabaseBrowseResponse {
  return {
    status: 'ready',
    columnDetails: [
      { name: 'id', type: 'bigint', nullable: false, primaryKey: true },
      { name: 'note', type: 'text', nullable: true, primaryKey: false },
    ],
    rows: [['1', 'hello'], ['2', null], ['3', '']],
    hasMore: true,
    offset: 0,
    filters: [],
    valueLimit: 2000,
    ...fields,
  } as DatabaseBrowseResponse
}

let wrapper: VueWrapper

async function open(): Promise<void> {
  wrapper = mount(DatabaseRowsPane, {
    props: {
      table: 'notes',
      schema: null,
      rowEstimate: 1200,
      readTable: (read: string, query: DatabaseRowQueryParams, refresh: boolean) => (read === 'rows' ? fetchRows(query, refresh) : fetchOther(read, query, refresh)),
      readySignal: 0,
    },
    attachTo: document.body,
  })
  await flushPromises()
}

const lastQuery = (): DatabaseRowQueryParams => fetchRows.mock.lastCall![0]

describe('DatabaseRowsPane', () => {
  beforeEach(() => fetchRows.mockReset().mockResolvedValue(page()))
  afterEach(() => wrapper.unmount())

  it('shows NULL and empty text as different things', async () => {
    await open()
    const rows = wrapper.findAll('[data-testid="database-rows"] tbody tr')

    expect(rows[0].text()).toContain('hello')
    expect(rows[1].text()).toContain('NULL')
    expect(rows[2].text()).not.toContain('NULL')
    expect(wrapper.get('[data-testid="row-range"]').text()).toBe('Rows 1 to 3 of about 1,200')
  })

  it('sorts up, then down, then not, and starts at the first page again', async () => {
    await open()
    await wrapper.get('[data-testid="next-page"]').trigger('click')
    await flushPromises()
    expect(lastQuery().page).toBe(2)

    const header = wrapper.get('button[title="Sort by note"]')

    for (const sort of [{ column: 'note', direction: 'asc' }, { column: 'note', direction: 'desc' }, null]) {
      await header.trigger('click')
      await flushPromises()
      expect(lastQuery()).toMatchObject({ sort, page: 1 })
    }
  })

  it('opens a row with every value, and filters by one of them', async () => {
    await open()
    await wrapper.get('button[aria-label="Open row 2"]').trigger('click')
    await flushPromises()
    const sheet = document.body.querySelector('[data-testid="row-sheet"]')!
    expect(sheet.textContent).toContain('NULL')

    sheet.querySelector<HTMLButtonElement>('button[aria-label="Show rows with the same note"]')!.click()
    await flushPromises()
    expect(lastQuery().filter).toEqual([{ column: 'note', operator: 'is_null', value: null }])

    await wrapper.get('button[aria-label="Remove filter on note"]').trigger('click')
    await flushPromises()
    expect(lastQuery().filter).toEqual([])
  })

  it('keeps the filters when the database refuses them, so they can be corrected', async () => {
    await open()
    await wrapper.get('button[aria-label="Open row 1"]').trigger('click')
    await flushPromises()
    fetchRows.mockResolvedValue(page({ status: 'failed', message: 'The database answered: no' }))
    document.body.querySelector<HTMLButtonElement>('button[aria-label="Show rows with the same id"]')!.click()
    await flushPromises()

    expect(wrapper.get('[role="alert"]').text()).toContain('The database answered: no')
    expect(wrapper.get('[data-testid="row-filters"]').text()).toContain('id')
  })

  it('counts the rows on request, and forgets the count when the filters change', async () => {
    fetchOther.mockReset().mockResolvedValue(page({ count: 1234 }))
    await open()
    await wrapper.get('[data-testid="count-rows"]').trigger('click')
    await flushPromises()

    expect(fetchOther.mock.lastCall).toEqual(['count', { filter: [] }, true])
    expect(wrapper.get('[data-testid="row-range"]').text()).toBe('Rows 1 to 3 of 1,234')
    expect(wrapper.find('[data-testid="count-rows"]').exists()).toBe(false)

    fetchRows.mockResolvedValue(page({ filters: [{ column: 'id', operator: 'eq', value: '1' }] }))
    await wrapper.get('button[aria-label="Open row 1"]').trigger('click')
    await flushPromises()
    document.body.querySelector<HTMLButtonElement>('button[aria-label="Show rows with the same id"]')!.click()
    await flushPromises()
    expect(wrapper.get('[data-testid="row-range"]').text()).toBe('Rows 1 to 3')
  })

  it.each([
    ['its primary key', true, { page: 1, limit: 1, filter: [{ column: 'id', operator: 'eq', value: '7' }], column: 'note' }],
    ['its place', false, { page: 51, limit: 1, filter: [], sort: null, column: 'note' }],
  ])('loads a long value in full by %s', async (_, primaryKey, query) => {
    const long = 'x'.repeat(2001)
    fetchRows.mockResolvedValue(page({
      rows: [['7', long]],
      offset: 50,
      columnDetails: [
        { name: 'id', type: 'bigint', nullable: false, primaryKey },
        { name: 'note', type: 'text', nullable: true, primaryKey: false },
      ],
    }))
    fetchOther.mockReset().mockResolvedValue(page({ value: `${long}the end`, valueLimit: 1_000_000 }))
    await open()
    await wrapper.get('button[aria-label="Open row 51"]').trigger('click')
    await flushPromises()
    document.body.querySelector<HTMLButtonElement>('[data-testid="load-full-note"]')!.click()
    await flushPromises()

    expect(fetchOther.mock.lastCall).toEqual(['value', query, true])
    const sheet = document.body.querySelector('[data-testid="row-sheet"]')!
    expect(sheet.textContent).toContain('the end')
    expect(sheet.textContent).not.toContain('Showing the first')
  })

  it('does not show the value of another row', async () => {
    fetchRows.mockResolvedValue(page({ rows: [['7', 'x'.repeat(2001)]] }))
    fetchOther.mockReset().mockResolvedValue(page({ value: 'something else', valueLimit: 1_000_000 }))
    await open()
    await wrapper.get('button[aria-label="Open row 1"]').trigger('click')
    await flushPromises()
    document.body.querySelector<HTMLButtonElement>('[data-testid="load-full-note"]')!.click()
    await flushPromises()

    const sheet = document.body.querySelector('[data-testid="row-sheet"]')!
    expect(sheet.textContent).toContain('This row has changed')
    expect(sheet.textContent).not.toContain('something else')
  })

  it('says that a table is empty', async () => {
    fetchRows.mockResolvedValue(page({ rows: [], hasMore: false }))
    await open()

    expect(wrapper.text()).toContain('This table is empty')
    expect(wrapper.find('[data-testid="next-page"]').exists()).toBe(false)
  })
})
