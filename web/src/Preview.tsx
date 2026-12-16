import { useEffect, useState } from 'react';
import { ApiError, fetchRows, rejectsUrl } from './api';
import { ACTIONS, REASONS } from './types';
import type { Action, Reason, RowsResponse, UploadResponse } from './types';

const PER_PAGE = 50;

interface Props {
  upload: UploadResponse;
  busy: boolean;
  onApply: () => void;
  onCancel: () => void;
}

export function Preview({ upload, busy, onApply, onCancel }: Props) {
  const { summary, token } = upload;
  const [action, setAction] = useState<Action | undefined>();
  const [reason, setReason] = useState<Reason | undefined>();
  const [page, setPage] = useState(1);
  const [data, setData] = useState<RowsResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    let current = true;
    setLoading(true);
    setError(null);
    fetchRows(token, { action, reason, page, perPage: PER_PAGE })
      .then((response) => current && setData(response))
      .catch((e: unknown) => current && setError(e instanceof ApiError ? e.message : 'Could not load rows.'))
      .finally(() => current && setLoading(false));
    return () => {
      current = false;
    };
  }, [token, action, reason, page]);

  const pages = data ? Math.max(1, Math.ceil(data.total / data.per_page)) : 1;
  const writes = summary.actions.create + summary.actions.update;
  const needFixing = summary.actions.skip + summary.actions.conflict - summary.reasons.stale_source;

  function chooseAction(next: Action | undefined) {
    setAction(next);
    setPage(1);
  }

  return (
    <section>
      <h2>2. Preview: {upload.file_name}</h2>
      <p>
        {summary.rows} rows. Nothing has been saved yet.
      </p>

      {upload.unknown_columns.length > 0 && (
        <p className="warning">
          Extra columns will be kept as extra data: {upload.unknown_columns.join(', ')}
        </p>
      )}

      <ul className="cards">
        {ACTIONS.map((a) => (
          <li key={a}>
            <button
              type="button"
              className={`card ${a} ${action === a ? 'selected' : ''}`}
              onClick={() => chooseAction(action === a ? undefined : a)}
              aria-pressed={action === a}
            >
              <strong>{summary.actions[a]}</strong>
              <span>{a}</span>
            </button>
          </li>
        ))}
      </ul>

      <div className="filters">
        <label>
          Action{' '}
          <select value={action ?? ''} onChange={(e) => chooseAction((e.target.value || undefined) as Action | undefined)}>
            <option value="">all</option>
            {ACTIONS.map((a) => (
              <option key={a} value={a}>
                {a}
              </option>
            ))}
          </select>
        </label>
        <label>
          Reason{' '}
          <select
            value={reason ?? ''}
            onChange={(e) => {
              setReason((e.target.value || undefined) as Reason | undefined);
              setPage(1);
            }}
          >
            <option value="">all</option>
            {REASONS.filter((r) => summary.reasons[r] > 0).map((r) => (
              <option key={r} value={r}>
                {r} ({summary.reasons[r]})
              </option>
            ))}
          </select>
        </label>
      </div>

      {error && (
        <p role="alert" className="error">
          {error}
        </p>
      )}

      <table>
        <thead>
          <tr>
            <th>Line</th>
            <th>Action</th>
            <th>Reason</th>
            <th>Details</th>
          </tr>
        </thead>
        <tbody>
          {data?.rows.map((row) => (
            <tr key={row.line} className={row.action}>
              <td>{row.line}</td>
              <td>{row.action}</td>
              <td>{row.reason}</td>
              <td>{row.message}</td>
            </tr>
          ))}
          {data && data.rows.length === 0 && (
            <tr>
              <td colSpan={4}>No rows match these filters.</td>
            </tr>
          )}
        </tbody>
      </table>
      {loading && <p className="hint">Loading…</p>}

      <div className="pager">
        <button type="button" disabled={page <= 1 || loading} onClick={() => setPage(page - 1)}>
          Previous
        </button>
        <span>
          Page {page} of {pages} ({data?.total ?? 0} rows)
        </span>
        <button type="button" disabled={page >= pages || loading} onClick={() => setPage(page + 1)}>
          Next
        </button>
      </div>

      <div className="actions">
        {needFixing > 0 && (
          <a href={rejectsUrl(token)} download="rejects.csv">
            Download rejects.csv ({needFixing} rows)
          </a>
        )}
        <button type="button" onClick={onCancel} disabled={busy}>
          Cancel
        </button>
        <button type="button" className="primary" onClick={onApply} disabled={busy}>
          {busy ? 'Applying…' : `Apply import (${writes} rows will be written)`}
        </button>
      </div>
    </section>
  );
}
