export const ACTIONS = ['create', 'update', 'unchanged', 'skip', 'conflict'] as const;
export type Action = (typeof ACTIONS)[number];

export const REASONS = [
  'ok',
  'invalid_email',
  'missing_field',
  'bad_date',
  'ends_before_start',
  'role_conflict_in_file',
  'stale_source',
  'duplicate_in_file',
] as const;
export type Reason = (typeof REASONS)[number];

export interface Summary {
  rows: number;
  actions: Record<Action, number>;
  reasons: Record<Reason, number>;
}

export interface UploadResponse {
  token: string;
  file_name: string;
  unknown_columns: string[];
  summary: Summary;
}

export interface PreviewRow {
  line: number;
  action: Action;
  reason: Reason;
  message: string;
}

export interface RowsResponse {
  rows: PreviewRow[];
  page: number;
  per_page: number;
  total: number;
}

export interface ImportResult {
  rows: number;
  created: number;
  updated: number;
  unchanged: number;
  skipped: number;
  conflicts: number;
  changed_meanwhile: number;
  seconds: number;
}

export interface RowFilters {
  action?: Action;
  reason?: Reason;
  page: number;
  perPage: number;
}
