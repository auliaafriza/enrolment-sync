import { useEffect, useState } from 'react';
import { ACTIONS, fetchRows, type Action, type Page, type Preview, type Row } from './api';

export function RowTable({ preview }: { preview: Preview }) {
  const [action, setAction] = useState<Action | ''>('');
  const [reason, setReason] = useState('');
  const [page, setPage] = useState(1);
  const [data, setData] = useState<Page | null>(null);
  const [error, setError] = useState('');

  useEffect(() => {
    let current = true; // ignore responses that arrive after the filters changed
    setError('');
    fetchRows(preview.id, action, reason, page)
      .then((next) => current && setData(next))
      .catch((e: Error) => current && setError(e.message));
    return () => {
      current = false;
    };
  }, [preview.id, action, reason, page]);

  const filter = (nextAction: Action | '', nextReason: string) => {
    setAction(nextAction);
    setReason(nextReason);
    setPage(1);
  };
  const pages = data ? Math.max(1, Math.ceil(data.total / data.pageSize)) : 1;

  return (
    <>
      <div className="ledger" aria-hidden="true">
        {ACTIONS.filter((a) => preview.summary.actions[a] > 0).map((a) => (
          <span
            key={a}
            className={`${a}${action !== '' && action !== a ? ' dim' : ''}`}
            style={{ flexGrow: preview.summary.actions[a] }}
          />
        ))}
      </div>

      <div className="filters" role="group" aria-label="Filter rows">
        <button type="button" className="tile" aria-pressed={action === ''} onClick={() => filter('', reason)}>
          <b>{preview.summary.rows}</b> all rows
        </button>
        {ACTIONS.map((a) => (
          <button
            key={a}
            type="button"
            className={`tile ${a}`}
            aria-pressed={action === a}
            onClick={() => filter(a, reason)}
          >
            <b>{preview.summary.actions[a]}</b> {a}
          </button>
        ))}
        <label className="reason">
          Reason{' '}
          <select value={reason} onChange={(e) => filter(action, e.target.value)}>
            <option value="">any</option>
            {Object.entries(preview.summary.reasons).map(([code, count]) => (
              <option key={code} value={code}>
                {code} ({count})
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

      {data && (
        <>
          <div className="scroll">
            <table>
              <thead>
                <tr>
                  <th>Row</th>
                  <th>Action</th>
                  <th>Reason</th>
                  <th>Person (as in the file)</th>
                  <th>Course / role</th>
                  <th>What changes and why (times in UTC)</th>
                </tr>
              </thead>
              <tbody>
                {data.rows.map((row) => (
                  <RowLine key={row.line} row={row} />
                ))}
                {data.rows.length === 0 && (
                  <tr>
                    <td colSpan={6}>No rows match these filters.</td>
                  </tr>
                )}
              </tbody>
            </table>
          </div>
          <p className="buttons">
            <button type="button" disabled={page <= 1} onClick={() => setPage(page - 1)}>
              Previous
            </button>
            <span>
              Page {page} of {pages} ({data.total} rows)
            </span>
            <button type="button" disabled={page >= pages} onClick={() => setPage(page + 1)}>
              Next
            </button>
          </p>
        </>
      )}
    </>
  );
}

function RowLine({ row }: { row: Row }) {
  return (
    <tr className={row.action}>
      <td data-label="Row">{row.line}</td>
      <td data-label="Action">
        <span className={`badge ${row.action}`}>{row.action}</span>
      </td>
      <td data-label="Reason">{row.reason}</td>
      <td data-label="Person">
        {row.raw.email}
        <br />
        <small>
          {row.raw.first_name} {row.raw.last_name}
        </small>
      </td>
      <td data-label="Course">
        {row.raw.course_code}
        <br />
        <small>{row.raw.role}</small>
      </td>
      <td data-label="Changes">
        {Object.entries(row.changes).map(([field, [before, after]]) => (
          <div key={field}>
            {field}: <del>{before}</del> → <ins>{after}</ins>
          </div>
        ))}
        {row.action === 'create' && <div>New enrolment</div>}
        {row.detail}
      </td>
    </tr>
  );
}
