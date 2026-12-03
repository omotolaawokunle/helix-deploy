import { describe, expect, it } from 'vitest'
import { formatEnvText, parseEnvText } from '@/lib/parseEnv'

function valuesOf(text: string): Record<string, string> {
  const { entries, problems } = parseEnvText(text)
  expect(problems).toEqual([])

  return Object.fromEntries(entries.map(entry => [entry.key, entry.value]))
}

describe('parseEnvText', () => {
  it('reads an ordinary .env file', () => {
    expect(valuesOf([
      '# The app',
      'APP_ENV=production',
      '',
      'export APP_KEY=base64:abc=',
      '  APP_NAME = "My shop"  ',
      'MAIL_USERNAME=',
      'MAIL_PASSWORD= # not used',
      'COLOR=red # like the logo',
      'PASSWORD=ab#cd',
      'PATTERN=\'^\\d+$\'',
    ].join('\r\n'))).toEqual({
      APP_ENV: 'production',
      APP_KEY: 'base64:abc=',
      APP_NAME: 'My shop',
      MAIL_USERNAME: '',
      MAIL_PASSWORD: '',
      COLOR: 'red',
      PASSWORD: 'ab#cd',
      PATTERN: '^\\d+$',
    })
  })

  it('reads a value that goes over more than one line, and the variable after it', () => {
    const { entries } = parseEnvText('KEY="-----BEGIN-----\nA=b\n-----END-----\n" # private\nNEXT=1')

    expect(entries).toEqual([
      { key: 'KEY', value: '-----BEGIN-----\nA=b\n-----END-----\n', line: 1 },
      { key: 'NEXT', value: '1', line: 5 },
    ])
  })

  it('reports every line that it cannot read, with its number', () => {
    const { entries, problems } = parseEnvText([
      'GOOD=1',
      'no separator',
      'lower=1',
      '=1',
      'GOOD=2',
      'TEXT="a"b',
      'OPEN="never closed',
      'AFTER=1',
    ].join('\n'))

    expect(entries.map(entry => entry.key)).toEqual(['GOOD'])
    expect(problems.map(problem => problem.line)).toEqual([2, 3, 4, 5, 6, 7])
    expect(problems[3]?.message).toContain('line 1')
  })
})

describe('formatEnvText', () => {
  it.each([
    '',
    'plain',
    'https://user:pass@example.test/?a=b&c=d',
    'with spaces',
    '  padded  ',
    ' ',
    '\t',
    'a#b',
    '#start',
    'a # b',
    '"quoted"',
    '\'quoted\'',
    'both \' and "',
    'it\'s $5 \\n',
    '${APP_NAME}',
    'back\\slash',
    'ends with \\',
    'ends with \\\'',
    'line\nbreak',
    'ends with a break\n',
    'windows\r\nbreak',
    '\nA=b\n# c\n',
    '`id`',
    '{"json": "a\\"b"}',
    '\u00a0',
    'é 日本 🚀',
  ])('writes %j so that it is read back unchanged', (value) => {
    const text = formatEnvText([{ key: 'A', value }, { key: 'B', value: 'next' }])

    // A text box turns every line break into \n.
    expect(valuesOf(text.replace(/\r\n?/g, '\n'))).toEqual({ A: value, B: 'next' })
  })

  it('only adds quotes when they are needed', () => {
    expect(formatEnvText([
      { key: 'APP_ENV', value: 'production' },
      { key: 'APP_NAME', value: 'My shop' },
      { key: 'EMPTY', value: '' },
    ])).toBe('APP_ENV=production\nAPP_NAME=\'My shop\'\nEMPTY=\n')
  })
})
