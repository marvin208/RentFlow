import { useEffect, useState } from 'react'
import Button from './Button.jsx'

export default function ToastHost() {
  const [toast, setToast] = useState(() => { const value = sessionStorage.getItem('rentflow:toast'); if (value) sessionStorage.removeItem('rentflow:toast'); return value || '' })
  const [tone, setTone] = useState('success')
  const [dialog, setDialog] = useState(null)
  const [inputValue, setInputValue] = useState('')
  useEffect(() => {
    function onToast(event) {
      const detail = event.detail
      setToast(typeof detail === 'string' ? detail : detail?.message || '')
      setTone(typeof detail === 'object' && detail?.tone === 'neutral' ? 'neutral' : 'success')
      window.setTimeout(() => setToast(''), 3500)
    }
    function replaceDialog(next) { setDialog(current => { current?.finish(current.mode === 'prompt' ? null : false); return next }) }
    function onConfirm(event) { replaceDialog({ ...event.detail, finish: event.detail.resolve }) }
    function onPrompt(event) { setInputValue(event.detail.initialValue || ''); replaceDialog({ ...event.detail, mode: 'prompt', finish: event.detail.resolve }) }
    window.addEventListener('rentflow:toast', onToast)
    window.addEventListener('rentflow:confirm', onConfirm)
    window.addEventListener('rentflow:prompt', onPrompt)
    return () => { window.removeEventListener('rentflow:toast', onToast); window.removeEventListener('rentflow:confirm', onConfirm); window.removeEventListener('rentflow:prompt', onPrompt) }
  }, [])
  function cancelDialog() { dialog?.finish(dialog?.mode === 'prompt' ? null : false); setDialog(null) }
  useEffect(() => {
    if (!dialog) return undefined
    function onKeyDown(event) { if (event.key === 'Escape') { dialog.finish(dialog.mode === 'prompt' ? null : false); setDialog(null) } }
    window.addEventListener('keydown', onKeyDown)
    return () => window.removeEventListener('keydown', onKeyDown)
  }, [dialog])
  return <>{toast && <div role="status" className={`fixed right-4 top-4 z-[120] rounded-xl px-4 py-3 text-sm font-medium text-white shadow-lg ${tone === 'neutral' ? 'bg-[#4e3b40]' : 'bg-green-800'}`}>{toast}</div>}{dialog && <div className="fixed inset-0 z-[110] grid place-items-center bg-black/45 p-4" onMouseDown={event => { if (event.target === event.currentTarget) cancelDialog() }}><section role="dialog" aria-modal="true" className="w-full max-w-md rounded-2xl bg-white p-5 shadow-2xl"><h2 className="font-display text-2xl text-burgundy">{dialog.title || 'Confirm'}</h2><p className="mt-3 text-sm leading-6 text-[#6e5c60]">{dialog.message}</p>{dialog.mode === 'prompt' && <label className="mt-4 block text-sm text-[#4e3b40]">{dialog.inputLabel}<input type={dialog.inputType || 'text'} autoFocus value={inputValue} onChange={event => setInputValue(event.target.value)} className="mt-1 w-full rounded-xl border border-[#702f4330] px-3 py-2.5" /></label>}<div className="mt-6 flex justify-end gap-2"><Button variant="secondary" onClick={cancelDialog}>Cancel</Button><Button variant={dialog.confirmLabel === 'Delete' ? 'danger' : 'primary'} onClick={() => { dialog.finish(dialog.mode === 'prompt' ? inputValue : true); setDialog(null) }}>{dialog.confirmLabel || 'Continue'}</Button></div></section></div>}</>
}
