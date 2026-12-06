/**
 * Parser client-side per importazione storica submission (CSV e JSON).
 * Supporta:
 * - CSV con rilevamento automatico delimitatore (`,`, `;`, `\t`), BOM UTF-8, virgolette e testi multiriga;
 * - JSON: array di oggetti, wrapper { items|data|rows: [...] } ed export JSON nativo di phpMyAdmin.
 */

function stripBom(text) {
  return text.charCodeAt(0) === 0xfeff ? text.slice(1) : text
}

export function normalizeSlug(raw) {
  return String(raw || '')
    .trim()
    .toLowerCase()
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .replace(/[^a-z0-9_]+/g, '_')
    .replace(/^_+|_+$/g, '')
}

function detectDelimiter(text) {
  const firstLine = []
  let inQuotes = false
  for (let i = 0; i < text.length; i++) {
    const ch = text[i]
    if (ch === '"') {
      inQuotes = !inQuotes
    } else if (!inQuotes && (ch === '\n' || ch === '\r')) {
      break
    } else if (!inQuotes) {
      firstLine.push(ch)
    }
  }
  const sample = firstLine.join('')
  const counts = {
    ';': (sample.match(/;/g) || []).length,
    ',': (sample.match(/,/g) || []).length,
    '\t': (sample.match(/\t/g) || []).length,
  }
  if (counts[';'] > counts[','] && counts[';'] >= counts['\t']) return ';'
  if (counts['\t'] > counts[','] && counts['\t'] > counts[';']) return '\t'
  return ','
}

function parseCsvMatrix(text, delimiter) {
  const rows = []
  let row = []
  let cell = ''
  let inQuotes = false

  for (let i = 0; i < text.length; i++) {
    const ch = text[i]
    const next = text[i + 1]

    if (inQuotes) {
      if (ch === '"' && next === '"') {
        cell += '"'
        i++
      } else if (ch === '"') {
        inQuotes = false
      } else {
        cell += ch
      }
      continue
    }

    if (ch === '"') {
      inQuotes = true
    } else if (ch === delimiter) {
      row.push(cell)
      cell = ''
    } else if (ch === '\r' && next === '\n') {
      row.push(cell)
      rows.push(row)
      row = []
      cell = ''
      i++
    } else if (ch === '\n' || ch === '\r') {
      row.push(cell)
      rows.push(row)
      row = []
      cell = ''
    } else {
      cell += ch
    }
  }

  if (cell !== '' || row.length > 0) {
    row.push(cell)
    rows.push(row)
  }

  return rows.filter((r) => r.some((v) => String(v).trim() !== ''))
}

export function parseCsv(rawText) {
  const text = stripBom(String(rawText || '')).trim()
  if (!text) throw new Error('Il file CSV è vuoto.')

  const delimiter = detectDelimiter(text)
  const matrix = parseCsvMatrix(text, delimiter)
  if (matrix.length < 2) {
    throw new Error('Il CSV deve contenere almeno una riga di intestazione e una riga di dati.')
  }

  const rawHeaders = matrix[0]
  const used = new Map()
  const columns = rawHeaders.map((h, idx) => {
    const base = String(h || '').trim() || `colonna_${idx + 1}`
    const count = (used.get(base) || 0) + 1
    used.set(base, count)
    return count === 1 ? base : `${base}_${count}`
  })

  const rows = []
  for (let i = 1; i < matrix.length; i++) {
    const cells = matrix[i]
    const obj = {}
    columns.forEach((col, cIdx) => {
      obj[col] = cells[cIdx] !== undefined ? cells[cIdx] : ''
    })
    rows.push(obj)
  }

  return { format: 'csv', delimiter, columns, rows }
}

export function parseJson(rawText) {
  const text = stripBom(String(rawText || '')).trim()
  if (!text) throw new Error('Il contenuto JSON è vuoto.')

  let decoded
  try {
    decoded = JSON.parse(text)
  } catch {
    throw new Error('JSON non valido: verifica la sintassi del file.')
  }

  let list = null
  if (Array.isArray(decoded)) {
    // Riconosce l'export JSON nativo di phpMyAdmin: [{ type: "header" }, { type: "table", data: [...] }]
    const pmaTable = decoded.find((item) => item && typeof item === 'object' && item.type === 'table' && Array.isArray(item.data))
    list = pmaTable ? pmaTable.data : decoded
  } else if (decoded && typeof decoded === 'object') {
    if (Array.isArray(decoded.items)) list = decoded.items
    else if (Array.isArray(decoded.data)) list = decoded.data
    else if (Array.isArray(decoded.rows)) list = decoded.rows
  }

  if (!Array.isArray(list) || list.length === 0) {
    throw new Error('Il JSON non contiene un elenco di righe importabili.')
  }

  const objectRows = list.filter((r) => r && typeof r === 'object' && !Array.isArray(r))
  if (objectRows.length === 0) {
    throw new Error('Ogni elemento del JSON deve essere un oggetto con coppie chiave/valore.')
  }

  const colSet = new Set()
  for (const r of objectRows) {
    for (const k of Object.keys(r)) colSet.add(k)
  }
  const columns = Array.from(colSet)

  return { format: 'json', delimiter: null, columns, rows: objectRows }
}

export function parseImportContent(rawText, filename = '') {
  const lower = String(filename || '').toLowerCase()
  const trimmed = stripBom(String(rawText || '')).trim()
  if (lower.endsWith('.json') || trimmed.startsWith('[') || trimmed.startsWith('{')) {
    return parseJson(rawText)
  }
  return parseCsv(rawText)
}

const META_DATE_NAMES = new Set([
  'created_at', 'created', 'data', 'data_invio', 'data_creazione', 'data_inserimento',
  'date', 'datetime', 'submitted_at', 'timestamp', 'sent_at', 'ora', 'data_ora',
])
const META_URL_NAMES = new Set([
  'source_url', 'url', 'pagina', 'page_url', 'origine', 'referer', 'referrer', 'source',
])
const META_IP_NAMES = new Set([
  'ip', 'ip_address', 'user_ip', 'remote_addr', 'indirizzo_ip',
])
const META_UA_NAMES = new Set([
  'user_agent', 'useragent', 'ua',
])
const JOOMLA_TECHNICAL_IGNORE = new Set([
  'id', 'catid', 'asset_id', 'state', 'published', 'ordering', 'checked_out',
  'checked_out_time', 'modified', 'modified_by', 'created_by', 'created_by_alias',
  'params', 'language', 'access', 'version', 'hits', 'featured',
])

const FIELD_SYNONYMS = {
  email: ['email', 'e_mail', 'mail', 'indirizzo_email', 'email_address', 'posta'],
  nome: ['nome', 'name', 'first_name', 'firstname', 'nominativo', 'nome_e_cognome', 'nome_cognome', 'full_name'],
  cognome: ['cognome', 'surname', 'last_name', 'lastname'],
  telefono: ['telefono', 'tel', 'phone', 'cellulare', 'mobile', 'numero_telefono'],
  messaggio: ['messaggio', 'message', 'testo', 'note', 'richiesta', 'body', 'commento', 'descrizione'],
  oggetto: ['oggetto', 'subject', 'titolo', 'argomento'],
  azienda: ['azienda', 'company', 'ragione_sociale', 'societa'],
}

/**
 * Propone una mappatura automatica intelligente tra colonne sorgente e campi del form ECF.
 */
export function autoMapColumns(columns, formFields) {
  const mapping = {}
  const usedTargets = new Set()

  const fieldIndex = formFields.map((f) => ({
    key: f.key,
    keySlug: normalizeSlug(f.key),
    labelSlug: normalizeSlug(f.label),
    type: f.type,
  }))

  for (const col of columns) {
    const slug = normalizeSlug(col)

    // 1) Colonne tecniche tipiche di Joomla/DB → ignora di default.
    if (JOOMLA_TECHNICAL_IGNORE.has(slug)) {
      mapping[col] = 'ignore'
      continue
    }

    // 2) Metadati standard submission (data, url, ip, user_agent).
    if (META_DATE_NAMES.has(slug) && !usedTargets.has('meta:created_at')) {
      mapping[col] = 'meta:created_at'
      usedTargets.add('meta:created_at')
      continue
    }
    if (META_URL_NAMES.has(slug) && !usedTargets.has('meta:source_url')) {
      mapping[col] = 'meta:source_url'
      usedTargets.add('meta:source_url')
      continue
    }
    if (META_IP_NAMES.has(slug) && !usedTargets.has('meta:ip')) {
      mapping[col] = 'meta:ip'
      usedTargets.add('meta:ip')
      continue
    }
    if (META_UA_NAMES.has(slug) && !usedTargets.has('meta:user_agent')) {
      mapping[col] = 'meta:user_agent'
      usedTargets.add('meta:user_agent')
      continue
    }

    // 3) Match esatto per key o label su un campo del form.
    let matchedField = fieldIndex.find(
      (f) => !usedTargets.has(`field:${f.key}`) && (f.keySlug === slug || f.labelSlug === slug)
    )

    // 4) Match per sinonimi comuni (es. "mail" → campo email, "nominativo" → campo nome).
    if (!matchedField) {
      for (const [canonical, aliases] of Object.entries(FIELD_SYNONYMS)) {
        if (!aliases.includes(slug)) continue
        matchedField = fieldIndex.find(
          (f) =>
            !usedTargets.has(`field:${f.key}`) &&
            (f.keySlug === canonical || aliases.includes(f.keySlug) || aliases.includes(f.labelSlug) || (canonical === 'email' && f.type === 'email'))
        )
        if (matchedField) break
      }
    }

    if (matchedField) {
      const target = `field:${matchedField.key}`
      mapping[col] = target
      usedTargets.add(target)
      continue
    }

    // 5) Colonna sconosciuta: conserva comunque nel payload come campo extra storico.
    mapping[col] = slug ? `extra:${slug}` : 'ignore'
  }

  return mapping
}
