// Cache LRU in memoria per gli object URL delle miniature allegate (`?inline=1`),
// così riaprire il dettaglio della stessa submission non riscarica ogni volta
// le immagini autenticate e non genera nuove righe nel Registro attività.
const MAX_ENTRIES = 40
const cache = new Map() // key -> objectUrl

export function getCachedThumb(key) {
  if (!cache.has(key)) return null
  const url = cache.get(key)
  // Sposta in fondo per mantenere l'ordine LRU.
  cache.delete(key)
  cache.set(key, url)
  return url
}

export function setCachedThumb(key, objectUrl) {
  if (cache.has(key)) {
    const prev = cache.get(key)
    if (prev !== objectUrl) URL.revokeObjectURL(prev)
    cache.delete(key)
  }
  cache.set(key, objectUrl)

  while (cache.size > MAX_ENTRIES) {
    const oldestKey = cache.keys().next().value
    const oldestUrl = cache.get(oldestKey)
    cache.delete(oldestKey)
    URL.revokeObjectURL(oldestUrl)
  }
}

export function clearThumbCache() {
  for (const url of cache.values()) {
    URL.revokeObjectURL(url)
  }
  cache.clear()
}
