import { useState, type DragEvent, type FormEvent } from 'react';
import { applyImport, createPreview, rejectsUrl, type Preview, type Summary } from './api';
import { RowTable } from './RowTable';

export function App() {
  const [file, setFile] = useState<File | null>(null);
  const [suspendMissing, setSuspendMissing] = useState(true);
  const [preview, setPreview] = useState<Preview | null>(null);
  const [result, setResult] = useState<Summary | null>(null);
  const [busy, setBusy] = useState<'preview' | 'apply' | null>(null);
  const [error, setError] = useState('');
  const [dragging, setDragging] = useState(false);

  // Anything that changes the input makes the preview on screen wrong, so drop it.
  const reset = () => {
    setPreview(null);
    setResult(null);
    setError('');
  };

  const run = async (kind: 'preview' | 'apply', work: () => Promise<void>) => {
    setBusy(kind);
    setError('');
    try {
      await work();
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Something went wrong.');
    } finally {
      setBusy(null);
    }
  };

  const choose = (next: File | null) => {
    setFile(next);
    reset();
  };

  const drop = (event: DragEvent) => {
    event.preventDefault();
    setDragging(false);
    const dropped = event.dataTransfer.files[0];
    if (dropped && busy === null) choose(dropped);
  };

  const upload = (event: FormEvent) => {
    event.preventDefault();
    if (!file) return;
    reset();
    void run('preview', async () => setPreview(await createPreview(file, suspendMissing)));
  };

  const apply = () => {
    if (!preview) return;
    void run('apply', async () => setResult((await applyImport(preview.id)).summary));
  };

  const changes = preview
    ? preview.summary.actions.create + preview.summary.actions.update + preview.summary.suspensions
    : 0;
  const rejected = preview
    ? preview.summary.rows -
      preview.summary.actions.create -
      preview.summary.actions.update -
      preview.summary.actions.unchanged -
      (preview.summary.reasons.duplicate_in_file ?? 0) -
      (preview.summary.reasons.stale_source ?? 0)
    : 0;
  const step = result ? 3 : preview ? 2 : 1;

  return (
    <>
      <header className="masthead">
        <div className="wrap">
          <h1>Enrolment Sync</h1>
          <p>See every change to your enrolments before it is written.</p>
          <ol className="steps">
            {['Choose a file', 'Check the changes', 'Apply'].map((name, i) => (
              <li key={name} aria-current={step === i + 1 ? 'step' : undefined} className={step > i + 1 ? 'done' : ''}>
                {name}
              </li>
            ))}
          </ol>
        </div>
      </header>

      <main className="wrap">
      <form onSubmit={upload} className="panel upload">
        <label
          className={`dropzone${dragging ? ' dragging' : ''}`}
          onDragOver={(e) => {
            e.preventDefault();
            setDragging(true);
          }}
          onDragLeave={() => setDragging(false)}
          onDrop={drop}
        >
          <input
            type="file"
            accept=".csv,text/csv"
            disabled={busy !== null}
            onChange={(e) => choose(e.target.files?.[0] ?? null)}
          />
          <strong>{file ? file.name : 'Choose a CSV file'}</strong>
          <span>
            {file ? `${Math.max(1, Math.round(file.size / 1024))} KB. Choose or drop another to replace it.` : 'or drop it here'}
          </span>
        </label>
        <label className="option">
          <input
            type="checkbox"
            checked={suspendMissing}
            disabled={busy !== null}
            onChange={(e) => {
              setSuspendMissing(e.target.checked);
              reset();
            }}
          />{' '}
          Suspend enrolments that are not in this file (untick for a partial export)
        </label>
        <button type="submit" className="primary" disabled={!file || busy !== null}>
          {busy === 'preview' ? 'Reading file…' : 'Preview'}
        </button>
      </form>

      {error && (
        <p role="alert" className="error">
          {error}
        </p>
      )}

      {preview && (
        <section className="panel">
          <h2>{result ? 'Result' : 'Preview'}: {preview.filename}</h2>

          {result ? (
            <p role="status" className="success">
              Import applied: {result.actions.create} created, {result.actions.update} updated,{' '}
              {result.suspensions} suspended, {result.actions.unchanged} unchanged,{' '}
              {result.actions.skip} skipped, {result.actions.conflict} in conflict.
            </p>
          ) : (
            <p>Nothing has been written yet.</p>
          )}

          {preview.summary.warnings.map((warning) => (
            <p key={warning} className="warning">
              {warning}
            </p>
          ))}

          {preview.summary.suspensions > 0 && (
            <details className="warning" open={preview.summary.suspensions <= 10}>
              <summary>
                {preview.summary.suspensions} active enrolment(s) {result ? 'were' : 'will be'} suspended
                because the file does not mention them
              </summary>
              <ul>
                {preview.suspensions.map((s) => (
                  <li key={`${s.email}/${s.course_code}`}>
                    {s.email}, {s.course_code} ({s.role})
                  </li>
                ))}
              </ul>
              {preview.summary.suspensions > preview.suspensions.length && (
                <p>Only the first {preview.suspensions.length} are listed.</p>
              )}
            </details>
          )}

          <p className="buttons">
            {!result && (
              <button type="button" className="primary" onClick={apply} disabled={busy !== null || changes === 0}>
                {busy === 'apply'
                  ? 'Applying…'
                  : `Apply: ${preview.summary.actions.create} create, ${preview.summary.actions.update} update, ${preview.summary.suspensions} suspend`}
              </button>
            )}
            {rejected > 0 && (
              <a href={rejectsUrl(preview.id)} download>
                Download rejects.csv ({rejected} row(s) to fix)
              </a>
            )}
          </p>

          <RowTable key={preview.id} preview={preview} />
        </section>
      )}
      </main>
    </>
  );
}
