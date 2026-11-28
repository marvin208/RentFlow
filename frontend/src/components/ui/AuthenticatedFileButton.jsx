import { useState } from 'react'
import { apiBlob } from '../../services/api.js'
import { openBlobInWindow } from '../../utils/fileDownloads.js'

export default function AuthenticatedFileButton({ path, filename, children, className = '' }) {
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')

  async function openFile() {
    if (loading) return
    setLoading(true)
    setError('')
    let previewWindow = null
    try {
      previewWindow = window.open('about:blank', '_blank')
      if (previewWindow) previewWindow.opener = null
      const blob = await apiBlob(path)
      openBlobInWindow(blob, previewWindow, filename)
    } catch (failure) {
      if (previewWindow && !previewWindow.closed) previewWindow.close()
      setError(`Could not open this file: ${failure?.message || 'Request failed.'}`)
    } finally {
      setLoading(false)
    }
  }

  return <span className="inline-flex flex-col items-start">
    <button type="button" className={`border-0 bg-transparent p-0 text-left text-burgundy underline disabled:opacity-60 ${className}`} onClick={openFile} disabled={loading}>
      {loading ? 'Loading…' : children}
    </button>
    {error && <span role="alert" className="mt-1 text-xs text-red-700">{error}</span>}
  </span>
}
