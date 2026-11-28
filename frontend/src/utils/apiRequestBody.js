export function serializeApiBody(body) {
  if (body == null || typeof body === 'string') return body
  if (typeof FormData !== 'undefined' && body instanceof FormData) return body

  const prototype = typeof body === 'object' ? Object.getPrototypeOf(body) : null
  if (prototype !== Object.prototype && prototype !== null) {
    const type = body?.constructor?.name || typeof body
    throw new TypeError(`API request body must be a plain object, FormData, or string; received ${type}.`)
  }
  if (typeof body !== 'object') {
    throw new TypeError(`API request body must be a plain object, FormData, or string; received ${typeof body}.`)
  }

  try {
    return JSON.stringify(body)
  } catch {
    throw new TypeError('API request body must be a JSON-serializable plain object.')
  }
}
