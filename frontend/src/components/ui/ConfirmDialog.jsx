import { useEffect } from 'react'
import Button from './Button.jsx'

export default function ConfirmDialog({ title, message, error, confirmLabel = 'Continue', busy = false, children, onCancel, onConfirm }) {
  useEffect(() => {
    function onKeyDown(event) { if (event.key === 'Escape' && !busy) onCancel?.() }
    window.addEventListener('keydown', onKeyDown)
    return () => window.removeEventListener('keydown', onKeyDown)
  }, [busy, onCancel])
  return <div className="fixed inset-0 z-[110] grid place-items-center bg-black/45 p-4" role="presentation" onMouseDown={event => { if (event.target === event.currentTarget && !busy) onCancel?.() }}><section role="dialog" aria-modal="true" aria-labelledby="confirm-dialog-title" className="w-full max-w-md rounded-2xl bg-white p-5 shadow-2xl"><h2 id="confirm-dialog-title" className="font-display text-2xl text-burgundy">{title}</h2><p className="mt-3 text-sm leading-6 text-[#6e5c60]">{message}</p>{error && <p role="alert" className="mt-3 rounded-lg bg-red-50 p-3 text-sm text-red-800">{error}</p>}{children && <div className="mt-4">{children}</div>}<div className="mt-6 flex justify-end gap-2"><Button type="button" variant="secondary" onClick={() => onCancel?.()} disabled={busy}>Cancel</Button><Button type="button" onClick={() => onConfirm?.()} disabled={busy}>{busy ? 'Saving...' : confirmLabel}</Button></div></section></div>
}
