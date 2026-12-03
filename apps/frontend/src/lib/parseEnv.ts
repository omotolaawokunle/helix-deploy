export interface EnvEntry {
  key: string
  value: string
  /** The line in the text where the variable starts, counted from 1. */
  line: number
}

export interface EnvTextProblem {
  line: number
  message: string
}

export interface ParsedEnvText {
  entries: EnvEntry[]
  problems: EnvTextProblem[]
}

const KEY_PATTERN = /^[A-Z][A-Z0-9_]*$/
const DOUBLE_QUOTE_ESCAPES: Record<string, string> = {
  'n': '\n',
  'r': '\r',
  't': '\t',
  '"': '"',
  '\\': '\\',
  '$': '$',
}

/**
 * Reads the text of a .env file by the usual rules: a # after a space starts a comment, text in
 * single quotes is taken as it is, and text in double quotes can have escapes such as \n. Text in
 * quotes can go over more than one line.
 *
 * A line that cannot be read is reported and never skipped. A skipped line would look the same
 * as a variable that was deleted.
 */
export function parseEnvText(text: string): ParsedEnvText {
  const lines = text.replace(/\r\n?/g, '\n').split('\n')
  const entries: EnvEntry[] = []
  const problems: EnvTextProblem[] = []
  const firstLineOf = new Map<string, number>()

  for (let index = 0; index < lines.length; index++) {
    const line = index + 1
    const content = (lines[index] ?? '').trim()

    if (content === '' || content.startsWith('#')) {
      continue
    }

    const assignment = content.replace(/^export\s+/, '')
    const separator = assignment.indexOf('=')

    if (separator === -1) {
      problems.push({ line, message: 'Write each variable as NAME=value.' })
      continue
    }

    const key = assignment.slice(0, separator).trim()
    const start = assignment.slice(separator + 1).trimStart()
    const quote = start[0]
    let value: string

    if (quote === '"' || quote === '\'') {
      // trim() may have removed spaces that are inside the quotes, so start from the raw line.
      const raw = lines[index] ?? ''
      const rest = [
        raw.slice(raw.indexOf(quote, raw.indexOf('=')) + 1),
        ...lines.slice(index + 1),
      ].join('\n')
      const quoted = readQuoted(rest, quote)

      if (quoted === null) {
        problems.push({ line, message: `The value of ${key} starts with a quote that is never closed.` })
        // Where the value ends is unknown, so nothing after it can be read either.
        break
      }

      index += quoted.lineBreaks

      if (!/^\s*$|^\s+#/.test(quoted.after)) {
        problems.push({ line, message: `There is text after the closing quote of ${key}.` })
        continue
      }

      value = quoted.value
    } else {
      value = start.replace(/(^|\s+)#.*$/, '').trimEnd()
    }

    if (!KEY_PATTERN.test(key)) {
      problems.push({
        line,
        message: key === ''
          ? 'There is no name before the = sign.'
          : `${key} is not a valid name. Use capital letters, numbers and underscores, and start with a letter.`,
      })
      continue
    }

    const firstLine = firstLineOf.get(key)

    if (firstLine !== undefined) {
      problems.push({ line, message: `${key} is already on line ${firstLine}. Keep one of them.` })
      continue
    }

    firstLineOf.set(key, line)
    entries.push({ key, value, line })
  }

  return { entries, problems }
}

/** Reads up to the closing quote. Returns null when there is none. */
function readQuoted(
  text: string,
  quote: string,
): { value: string, lineBreaks: number, after: string } | null {
  let value = ''
  let lineBreaks = 0

  for (let position = 0; position < text.length; position++) {
    const character = text[position] ?? ''

    if (character === quote) {
      return { value, lineBreaks, after: text.slice(position + 1).split('\n', 1)[0] ?? '' }
    }

    const escaped = quote === '"' && character === '\\'
      ? DOUBLE_QUOTE_ESCAPES[text[position + 1] ?? '']
      : undefined

    if (escaped !== undefined) {
      value += escaped
      position++
      continue
    }

    if (character === '\n') {
      lineBreaks++
    }

    value += character
  }

  return null
}

/** Writes variables as text that parseEnvText reads back to exactly the same values. */
export function formatEnvText(variables: Array<{ key: string, value: string }>): string {
  return variables.map(({ key, value }) => `${key}=${formatEnvValue(value)}\n`).join('')
}

function formatEnvValue(value: string): string {
  if (/^[^\s"'\\#$`]*$/.test(value)) {
    return value
  }

  // Single quotes need no escapes, so the value stays readable.
  if (!/['\r\n]/.test(value)) {
    return `'${value}'`
  }

  return `"${value.replace(/["\\$]/g, '\\$&').replace(/\r/g, '\\r')}"`
}
