export default function Panel({ title, subtitle, actions, children, className = '', id }) {
  return (
    <section id={id} className={`min-w-0 max-w-full rounded-2xl border border-[#702f4318] bg-white p-5 shadow-sm sm:p-6 ${className}`}>
      {(title || actions) && <div className="mb-5 flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0 max-w-full">{title && <h2 className="font-display text-xl text-burgundy">{title}</h2>}{subtitle && <p className="mt-1 text-sm text-[#806f72]">{subtitle}</p>}</div>
        {actions}
      </div>}
      {children}
    </section>
  )
}
