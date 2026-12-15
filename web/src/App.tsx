import { useEffect, useState, type FormEvent } from 'react'
import './App.css'

type Summary = { total: number; counts: Record<string, number> }
type ImportRow = {
  line: number
  action: string
  reason: string
  raw: string[]
}
type RowsResponse = {
  page: number
  page_size: number
  total: number
  rows: ImportRow[]
}
type PreviewResponse = { preview_id: string; summary: Summary }
type ApplyResponse = { result: Summary }
type ApiResponse<T> = T & { error?: string }

const actions = ['create', 'update', 'unchanged', 'skip', 'conflict']
const reasons = [
  'missing_field',
  'invalid_email',
  'bad_date',
  'ends_before_start',
  'role_conflict_in_file',
  'duplicate_in_file',
  'stale_source',
  'ok',
]

async function request<T>(url: string, init?: RequestInit): Promise<T> {
  const response = await fetch(url, init)
  const body = await response.text()
  let payload: ApiResponse<T> | undefined
  if (body !== '') {
    try {
      payload = JSON.parse(body) as ApiResponse<T>
    } catch {
      if (response.ok) {
        throw new Error(`Server returned a non-JSON response (${response.status}).`)
      }
    }
  }
  if (!response.ok) {
    const detail = payload?.error ?? body.slice(0, 200)
    throw new Error(`Request failed (${response.status})${detail ? `: ${detail}` : ''}`)
  }
  if (!payload) {
    throw new Error(`Server returned an empty response (${response.status}). Check the API server and /api proxy.`)
  }
  return payload
}

function App() {
  const [file, setFile] = useState<File | null>(null)
  const [previewId, setPreviewId] = useState('')
  const [summary, setSummary] = useState<Summary | null>(null)
  const [rows, setRows] = useState<ImportRow[]>([])
  const [total, setTotal] = useState(0)
  const [page, setPage] = useState(1)
  const [action, setAction] = useState('')
  const [reason, setReason] = useState('')
  const [result, setResult] = useState<Summary | null>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  useEffect(() => {
    if (!previewId) return
    const params = new URLSearchParams({ page: String(page) })
    if (action) params.set('action', action)
    if (reason) params.set('reason', reason)
    let active = true

    request<RowsResponse>(`/api/preview/${previewId}/rows?${params}`)
      .then((response) => {
        if (active) {
          setRows(response.rows)
          setTotal(response.total)
        }
      })
      .catch((cause: unknown) => {
        if (active) setError(cause instanceof Error ? cause.message : 'Unable to load preview rows.')
      })

    return () => {
      active = false
    }
  }, [previewId, page, action, reason])

  async function createPreview(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (!file) return
    setBusy(true)
    setError('')
    setResult(null)
    setPreviewId('')
    try {
      const body = new FormData()
      body.append('file', file)
      const response = await request<PreviewResponse>('/api/preview', { method: 'POST', body })
      setSummary(response.summary)
      setPreviewId(response.preview_id)
      setPage(1)
      setAction('')
      setReason('')
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : 'Unable to preview this file.')
    } finally {
      setBusy(false)
    }
  }

  async function applyPreview() {
    if (!previewId) return
    setBusy(true)
    setError('')
    try {
      const response = await request<ApplyResponse>('/api/apply', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ preview_id: previewId }),
      })
      setResult(response.result)
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : 'Unable to apply this preview.')
    } finally {
      setBusy(false)
    }
  }

  const pageCount = Math.max(1, Math.ceil(total / 50))

  return (
    <main className="app-shell">
      <header className="topbar">
        <a className="brand" href="/" aria-label="Enrolment Sync home">
          <span className="brand-mark">ES</span>
          <span>Enrolment Sync</span>
        </a>
        <span className="status-pill"><span /> Import workspace</span>
      </header>

      <section className="intro">
        <p className="eyebrow">DATA OPERATIONS / ENROLMENTS</p>
        <h1>Review before you sync.</h1>
        <p className="intro-copy">
          Upload a CSV to inspect every planned change. Nothing is written until you apply the preview.
        </p>
      </section>

      <section className="panel upload-panel" aria-labelledby="upload-title">
        <div className="panel-heading">
          <div>
            <p className="step-label">STEP 01</p>
            <h2 id="upload-title">Choose a source file</h2>
          </div>
          <span className="file-format">CSV</span>
        </div>
        <form className="upload-form" onSubmit={createPreview}>
          <label className="file-picker">
            <input
              type="file"
              accept=".csv,text/csv"
              onChange={(event) => setFile(event.currentTarget.files?.[0] ?? null)}
            />
            <span className="file-icon" aria-hidden="true">↑</span>
            <span className="file-picker-copy">
              <strong>{file?.name ?? 'Select a CSV file'}</strong>
              <small>{file ? `${(file.size / 1024).toFixed(1)} KB` : 'Choose the enrolment export from your device'}</small>
            </span>
            <span className="browse-button">Browse files</span>
          </label>
          <button className="primary-button" type="submit" disabled={!file || busy}>
            {busy && !previewId ? 'Building preview…' : 'Preview import'} <span aria-hidden="true">→</span>
          </button>
        </form>
      </section>

      {error && <div className="error-banner" role="alert">{error}</div>}

      {summary && previewId && (
        <>
          <section className="summary-section" aria-labelledby="summary-title">
            <div className="section-heading">
              <div>
                <p className="step-label">STEP 02</p>
                <h2 id="summary-title">Import preview</h2>
              </div>
              <span className="total-badge">{summary.total.toLocaleString()} rows checked</span>
            </div>
            <div className="summary-grid">
              {actions.map((name) => (
                <article className={`summary-card action-${name}`} key={name}>
                  <span>{name}</span>
                  <strong>{(summary.counts[name] ?? 0).toLocaleString()}</strong>
                </article>
              ))}
            </div>
          </section>

          <section className="panel rows-panel" aria-labelledby="rows-title">
            <div className="section-heading rows-heading">
              <div>
                <p className="step-label">ROW DETAILS</p>
                <h2 id="rows-title">Planned changes</h2>
              </div>
              <a className="download-link" href={`/api/preview/${previewId}/rejects.csv`}>
                ↓ <span>Download rejects.csv</span>
              </a>
            </div>
            <div className="filters">
              <label>
                <span>Action</span>
                <select value={action} onChange={(event) => { setAction(event.target.value); setPage(1) }}>
                  <option value="">All actions</option>
                  {actions.map((value) => <option key={value} value={value}>{value}</option>)}
                </select>
              </label>
              <label>
                <span>Reason</span>
                <select value={reason} onChange={(event) => { setReason(event.target.value); setPage(1) }}>
                  <option value="">All reasons</option>
                  {reasons.map((value) => <option key={value} value={value}>{value}</option>)}
                </select>
              </label>
              <span className="match-count">{total.toLocaleString()} matching rows</span>
            </div>
            <div className="table-scroll">
              <table>
                <thead>
                  <tr><th>Line</th><th>Action</th><th>Reason</th><th>Raw row</th></tr>
                </thead>
                <tbody>
                  {rows.length ? rows.map((row) => (
                    <tr key={row.line}>
                      <td className="line-number">{row.line}</td>
                      <td><span className={`action-tag action-${row.action}`}>{row.action}</span></td>
                      <td className="reason-cell">{row.reason}</td>
                      <td><code className="raw-row">{JSON.stringify(row.raw)}</code></td>
                    </tr>
                  )) : (
                    <tr><td className="empty-state" colSpan={4}>No rows match these filters.</td></tr>
                  )}
                </tbody>
              </table>
            </div>
            <div className="pagination">
              <span>Page {page} of {pageCount}</span>
              <div>
                <button type="button" onClick={() => setPage((current) => Math.max(1, current - 1))} disabled={page <= 1}>Previous</button>
                <button type="button" onClick={() => setPage((current) => Math.min(pageCount, current + 1))} disabled={page >= pageCount}>Next</button>
              </div>
            </div>
          </section>

          <section className="apply-bar">
            <div>
              <p className="step-label">STEP 03</p>
              <strong>Ready to apply these changes?</strong>
              <span>The import will be committed as one database transaction.</span>
            </div>
            <button className="primary-button apply-button" type="button" onClick={applyPreview} disabled={busy}>
              {busy && previewId ? 'Applying…' : 'Apply import'} <span aria-hidden="true">→</span>
            </button>
          </section>
        </>
      )}

      {result && (
        <section className="result-panel" aria-live="polite">
          <div className="result-check">✓</div>
          <div>
            <h2>Import applied</h2>
            <p>{result.total.toLocaleString()} rows processed successfully.</p>
            <div className="result-counts">
              {Object.entries(result.counts).map(([name, count]) => (
                <span key={name}><strong>{count}</strong> {name}</span>
              ))}
            </div>
          </div>
        </section>
      )}

      <footer>ENROLMENT SYNC <span>·</span> CSV IMPORT TOOL</footer>
    </main>
  )
}

export default App
