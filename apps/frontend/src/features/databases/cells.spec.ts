import { describe, expect, it } from 'vitest'
import { isCutValue, previewCell, readableCell } from '@/features/databases/cells'

describe('cells', () => {
  it('puts a value on one line and shortens it', () => {
    expect(previewCell('two\n  lines')).toBe('two lines')
    expect(previewCell('x'.repeat(500))).toHaveLength(201)
  })

  it('lays out JSON', () => {
    expect(readableCell('{"a":1}', 'jsonb')).toBe('{\n  "a": 1\n}')
    expect(readableCell('{broken', 'json')).toBe('{broken')
    expect(readableCell('{"a":1}', 'character varying(20)')).toBe('{"a":1}')
  })

  it('does not round long numbers inside JSON', () => {
    const value = '{"id": 12345678901234567890}'

    expect(readableCell(value, 'json')).toBe(value)
  })

  it('counts characters like the database when it checks if a value was cut', () => {
    expect(isCutValue('👩'.repeat(10), 10)).toBe(false)
    expect(isCutValue('👩'.repeat(11), 10)).toBe(true)
    expect(isCutValue(null, 10)).toBe(false)
  })
})
