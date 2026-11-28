import { formatDate, formatDateTime } from '../../utils/formatters.js'

export default function DataTable({ columns, rows, empty = 'Nothing to display yet.' }) {
  if (!rows?.length) return <p className="rounded-xl bg-cream/70 p-4 text-sm text-[#806f72]">{empty}</p>
  return <div className="w-full max-w-full overflow-x-auto rounded-xl border border-[#702f4318]">
    <table className="w-full table-fixed divide-y divide-[#702f4318] text-left text-sm">
      <thead className="bg-cream/60 text-xs uppercase tracking-wide text-[#806f72]"><tr>{columns.map((column) => <th key={column.key} className="break-words px-4 py-3 font-semibold [overflow-wrap:anywhere]">{column.label}</th>)}</tr></thead>
      <tbody className="divide-y divide-[#702f4318] bg-white">{rows.map((row, index) => <tr key={row.id ?? index} className="align-top">{columns.map((column) => {
        const value = row[column.key]
        const cell = column.render ? column.render(row) : /^(paid_at|created_at|updated_at|publish_at|expires_at|used_at|revoked_at|verified_at|read_at|responded_at|resolved_at)$/.test(column.key) ? formatDateTime(value) : /(_date|^due_date$|^move_in_date$|^lease_end_date$|^date$|^preview_date$|^date_paid$|^date_received$)/.test(column.key) ? formatDate(value) : value ?? '—'
        return <td key={column.key} className="max-w-0 px-4 py-3 text-[#4e3b40] [overflow-wrap:anywhere]">{cell}</td>
      })}</tr>)}</tbody>
    </table>
  </div>
}
