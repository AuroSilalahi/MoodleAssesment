import { useState } from 'react';
import { ApiError, applyImport, uploadFile } from './api';
import { Preview } from './Preview';
import { ResultView } from './ResultView';
import type { ImportResult, UploadResponse } from './types';

type Stage =
  | { name: 'upload' }
  | { name: 'preview'; upload: UploadResponse }
  | { name: 'done'; upload: UploadResponse; result: ImportResult };

function messageOf(error: unknown): string {
  return error instanceof ApiError || error instanceof Error ? error.message : 'Something went wrong.';
}

export function App() {
  const [stage, setStage] = useState<Stage>({ name: 'upload' });
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function run(work: () => Promise<void>) {
    setBusy(true);
    setError(null);
    try {
      await work();
    } catch (e) {
      setError(messageOf(e));
    } finally {
      setBusy(false);
    }
  }

  const onUpload = (file: File) =>
    run(async () => setStage({ name: 'preview', upload: await uploadFile(file) }));

  const onApply = (upload: UploadResponse) =>
    run(async () => setStage({ name: 'done', upload, result: await applyImport(upload.token) }));

  return (
    <main>
      <h1>Enrolment Sync</h1>

      {error && (
        <p role="alert" className="error">
          {error}
        </p>
      )}

      {stage.name === 'upload' && (
        <section>
          <h2>1. Choose a CSV file</h2>
          <input
            type="file"
            accept=".csv,text/csv"
            disabled={busy}
            onChange={(e) => {
              const file = e.target.files?.[0];
              if (file) void onUpload(file);
              e.target.value = '';
            }}
          />
          {busy && <p>Reading and checking the file…</p>}
          <p className="hint">Nothing is saved yet. You will see a preview first.</p>
        </section>
      )}

      {stage.name === 'preview' && (
        <Preview
          upload={stage.upload}
          busy={busy}
          onApply={() => void onApply(stage.upload)}
          onCancel={() => {
            setError(null);
            setStage({ name: 'upload' });
          }}
        />
      )}

      {stage.name === 'done' && (
        <ResultView
          upload={stage.upload}
          result={stage.result}
          onAnother={() => setStage({ name: 'upload' })}
        />
      )}
    </main>
  );
}
