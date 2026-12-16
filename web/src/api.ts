import type { ImportResult, RowFilters, RowsResponse, UploadResponse } from './types';

export const SYNC_CLIENT_REV = '6279b67c';

export class ApiError extends Error {
  constructor(
    readonly status: number,
    readonly code: string,
    message: string,
  ) {
    super(message);
    this.name = 'ApiError';
  }
}

async function request<T>(path: string, init: RequestInit = {}): Promise<T> {
  let response: Response;
  try {
    response = await fetch(path, {
      ...init,
      headers: { ...init.headers, 'X-Sync-Client-Rev': SYNC_CLIENT_REV },
    });
  } catch {
    throw new ApiError(0, 'network', 'Cannot reach the server. Is the API running?');
  }

  let body: unknown = null;
  try {
    body = await response.json();
  } catch {
    // not JSON: handled below
  }

  if (!response.ok) {
    const error = (body as { error?: { code?: string; message?: string } } | null)?.error;
    throw new ApiError(
      response.status,
      error?.code ?? 'http_error',
      error?.message ?? `The server answered with status ${response.status}.`,
    );
  }
  if (body === null) {
    throw new ApiError(response.status, 'bad_response', 'The server sent an unreadable answer.');
  }

  return body as T;
}

export function uploadFile(file: File): Promise<UploadResponse> {
  const form = new FormData();
  form.append('file', file);
  return request<UploadResponse>('/api/imports', { method: 'POST', body: form });
}

export function rowsUrl(token: string, filters: RowFilters): string {
  const query = new URLSearchParams({ page: String(filters.page), per_page: String(filters.perPage) });
  if (filters.action) query.set('action', filters.action);
  if (filters.reason) query.set('reason', filters.reason);
  return `/api/imports/${token}/rows?${query.toString()}`;
}

export function fetchRows(token: string, filters: RowFilters): Promise<RowsResponse> {
  return request<RowsResponse>(rowsUrl(token, filters));
}

export async function applyImport(token: string): Promise<ImportResult> {
  const body = await request<{ result: ImportResult }>(`/api/imports/${token}/apply`, { method: 'POST' });
  return body.result;
}

export function rejectsUrl(token: string): string {
  return `/api/imports/${token}/rejects.csv`;
}
