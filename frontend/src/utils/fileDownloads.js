function safeFilename(filename) {
  return String(filename || 'download').split(/[\\/]/).pop() || 'download'
}

export function downloadBlob(blob, filename) {
  const objectUrl = URL.createObjectURL(blob)
  const anchor = document.createElement('a')
  anchor.href = objectUrl
  anchor.download = safeFilename(filename)
  anchor.style.display = 'none'
  try {
    document.body.appendChild(anchor)
    anchor.click()
  } finally {
    anchor.remove()
    window.setTimeout(() => URL.revokeObjectURL(objectUrl), 1000)
  }
}

export function openBlobInWindow(blob, previewWindow, filename) {
  if (!previewWindow) {
    downloadBlob(blob, filename)
    return
  }

  const objectUrl = URL.createObjectURL(blob)
  try {
    previewWindow.location.replace(objectUrl)
  } catch (error) {
    URL.revokeObjectURL(objectUrl)
    throw error
  }
  window.setTimeout(() => URL.revokeObjectURL(objectUrl), 5 * 60 * 1000)
}
