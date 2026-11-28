export default function Button({ children, variant = 'primary', className = '', ...props }) {
  const base = 'inline-flex items-center justify-center rounded-xl px-4 py-2.5 text-sm font-semibold transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-burgundy disabled:cursor-not-allowed disabled:opacity-60'
  const style = variant === 'secondary'
    ? 'border border-[#702f4340] bg-white text-burgundy hover:bg-cream'
    : variant === 'danger'
      ? 'bg-red-700 text-white hover:bg-red-800'
      : 'bg-burgundy text-white hover:bg-[#592436]'
  return <button className={`${base} ${style} ${className}`} {...props}>{children}</button>
}
