import type { DatabaseCell } from '@/features/databases/types'

const MAX_PREVIEW = 200

/** One line for the grid. Line breaks become spaces, so every row keeps the same height. */
export function previewCell(value: string): string {
  const line = value.slice(0, MAX_PREVIEW + 1).replace(/\s+/g, ' ')

  return line.length > MAX_PREVIEW ? `${line.slice(0, MAX_PREVIEW)}…` : line
}

export function isCutValue(value: DatabaseCell, limit: number | null): boolean {
  // Counted in characters, as the database does. `length` counts an emoji as two.
  return value !== null && limit !== null && value.length > limit && [...value].length > limit
}

/** Lays out JSON over several lines. Anything else stays as it is. */
export function readableCell(value: DatabaseCell, type: string): string {
  if (value === null) {
    return ''
  }

  // JavaScript rounds long numbers, and showing a wrong id is worse than showing one line.
  if (!/^(json|longtext|text)/i.test(type) || !/^\s*[[{]/.test(value) || /\d{16,}|\d\.\d{15,}/.test(value)) {
    return value
  }

  try {
    return JSON.stringify(JSON.parse(value), null, 2)
  } catch {
    return value
  }
}
