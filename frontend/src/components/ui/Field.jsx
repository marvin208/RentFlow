import { useState } from 'react'

export default function Field({ label, error, as = 'input', options, className = '', ...props }) {
  const [visible, setVisible] = useState(false)
  const common = `mt-1.5 w-full rounded-xl border ${error ? 'border-red-600 ring-1 ring-red-200' : 'border-[#702f4330]'} bg-white px-3.5 py-2.5 text-sm text-[#34252a] outline-none transition focus:border-burgundy focus:ring-2 focus:ring-[#702f4320] ${className}`
  const inputType = props.type === 'password' ? (visible ? 'text' : 'password') : props.type
  const inputProps = { ...props, type: inputType, ...(props.type === 'email' ? { pattern: '^[A-Za-z0-9._%+-]+@gmail\\.com$', title: 'Enter a valid Gmail address ending in @gmail.com.' } : {}) }
  return <label className="block text-sm font-medium text-[#4e3b40]">
    {label}
    {as === 'select' ? <select aria-invalid={Boolean(error)} className={common} {...props}>{options?.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}</select>
      : as === 'textarea' ? <textarea aria-invalid={Boolean(error)} className={common} {...props} /> : props.type === 'password' ? <span className="relative block"><input aria-invalid={Boolean(error)} className={`${common} pr-12`} {...inputProps} /><button type="button" onClick={() => setVisible((value) => !value)} aria-label={visible ? 'Hide password' : 'Show password'} aria-pressed={visible} className="absolute inset-y-1 right-1 grid w-10 place-items-center rounded-lg text-[#806f72] hover:text-burgundy focus-visible:outline-2 focus-visible:outline-burgundy">{visible ? <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" className="h-5 w-5" aria-hidden="true"><path d="M3 3l18 18M10.6 10.6a2 2 0 002.8 2.8"/><path d="M9.9 5.2A10.9 10.9 0 0112 5c5 0 8.5 4.1 9.5 7-.4 1.2-1.3 2.5-2.5 3.6M6.2 6.2C4.1 7.4 2.9 9.4 2.5 12c.9 2.9 4.5 7 9.5 7 1.5 0 2.9-.4 4.1-1.1"/></svg> : <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" className="h-5 w-5" aria-hidden="true"><path d="M2.5 12s3.5-7 9.5-7 9.5 7 9.5 7-3.5 7-9.5 7-9.5-7-9.5-7z"/><circle cx="12" cy="12" r="2.5"/></svg>}</button></span> : <input aria-invalid={Boolean(error)} className={common} {...inputProps} />}
    {error && <span className="mt-1 block text-xs text-red-700">{error}</span>}
  </label>
}
