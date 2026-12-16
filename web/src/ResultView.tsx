import { rejectsUrl } from './api';
import type { ImportResult, UploadResponse } from './types';

interface Props {
  upload: UploadResponse;
  result: ImportResult;
  onAnother: () => void;
}

export function ResultView({ upload, result, onAnother }: Props) {
  const needFixing =
    upload.summary.actions.skip + upload.summary.actions.conflict - upload.summary.reasons.stale_source;

  return (
    <section>
      <h2>3. Import finished</h2>
      <dl className="result">
        <dt>Rows in file</dt>
        <dd>{result.rows}</dd>
        <dt>Created</dt>
        <dd>{result.created}</dd>
        <dt>Updated</dt>
        <dd>{result.updated}</dd>
        <dt>Unchanged</dt>
        <dd>{result.unchanged}</dd>
        <dt>Skipped</dt>
        <dd>{result.skipped}</dd>
        <dt>Conflicts</dt>
        <dd>{result.conflicts}</dd>
        <dt>Time</dt>
        <dd>{result.seconds} s</dd>
      </dl>
      {result.changed_meanwhile > 0 && (
        <p className="warning">
          {result.changed_meanwhile} rows were changed by someone else while importing and were left as they were.
        </p>
      )}
      <div className="actions">
        {needFixing > 0 && (
          <a href={rejectsUrl(upload.token)} download="rejects.csv">
            Download rejects.csv ({needFixing} rows)
          </a>
        )}
        <button type="button" className="primary" onClick={onAnother}>
          Import another file
        </button>
      </div>
    </section>
  );
}
