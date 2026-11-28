import { serializeApiBody } from '../utils/apiRequestBody.js'
import { beginMutation, endMutation } from './requestActivity.js'

let csrfReady = false

export class ApiError extends Error {
  constructor(message, status, errors = {}) {
    super(message)
    this.status = status
    this.errors = errors
  }
}

function csrfToken() {
  const entry = document.cookie.split('; ').find((cookie) => cookie.startsWith('XSRF-TOKEN='))
  return entry ? decodeURIComponent(entry.slice('XSRF-TOKEN='.length)) : ''
}

export async function refreshCsrf() {
  csrfReady = false
  const response = await fetch('/sanctum/csrf-cookie', { credentials: 'include', headers: { Accept: 'application/json' } })
  if (!response.ok) throw new ApiError('Could not initialize a secure session. Check that the Laravel server is running.', response.status)
  csrfReady = true
}

async function ensureCsrf() {
  if (!csrfReady) await refreshCsrf()
}

async function request(path, options = {}, responseType = 'json') {
  const { background = false, ...fetchOptions } = options
  const method = (fetchOptions.method || 'GET').toUpperCase()
  const mutating = !['GET', 'HEAD', 'OPTIONS'].includes(method)
  if (mutating) await ensureCsrf()

  const headers = new Headers(fetchOptions.headers || {})
  headers.set('Accept', 'application/json')
  headers.set('X-Requested-With', 'XMLHttpRequest')
  if (mutating) headers.set('X-XSRF-TOKEN', csrfToken())

  let body = options.body
  if (body != null && !(typeof FormData !== 'undefined' && body instanceof FormData) && typeof body !== 'string') {
    headers.set('Content-Type', 'application/json')
    body = serializeApiBody(body)
  }

  let response
  if (mutating) beginMutation()
  try {
    response = await fetch(path.startsWith('/api') || path.startsWith('/sanctum') ? path : `/api${path}`, {
      ...fetchOptions,
      method,
      headers,
      body,
      credentials: 'include',
    })
  } finally {
    if (mutating) endMutation()
  }
  const type = response.headers.get('content-type') || ''
  const result = type.includes('application/json') ? await response.json() : null
  if (!response.ok) {
    if (response.status === 419) csrfReady = false
    const errors = result?.errors || {}
    const requestPath = path.startsWith('/api') || path.startsWith('/sanctum') ? path : `/api${path}`
    if (response.status === 401 && requestPath !== '/api/auth/logout' && !background) {
      window.dispatchEvent(new Event('rentflow:unauthorized'))
    }
    const message = response.status === 401
      ? 'Your session ended or you signed in somewhere else. Please log in again.'
      : result?.message || Object.values(errors).flat()[0] || `Request failed (${response.status}).`
    throw new ApiError(message, response.status, errors)
  }
  return responseType === 'blob' ? response.blob() : result
}

export async function api(path, options = {}) {
  return request(path, options)
}

export async function apiBlob(path, options = {}) {
  return request(path, options, 'blob')
}

export async function upload(path, formData, method = 'POST') {
  return api(path, { method, body: formData })
}
