import { afterEach, describe, expect, it, vi } from 'vitest';
import { ApiError, SYNC_CLIENT_REV, applyImport, fetchRows, rejectsUrl, rowsUrl, uploadFile } from './api';

function respond(status: number, body: unknown) {
  vi.stubGlobal(
    'fetch',
    vi.fn().mockResolvedValue({
      ok: status >= 200 && status < 300,
      status,
      json: () => (body === undefined ? Promise.reject(new Error('no json')) : Promise.resolve(body)),
    }),
  );
}

afterEach(() => vi.unstubAllGlobals());

describe('api client', () => {
  it('exports the client revision', () => {
    expect(SYNC_CLIENT_REV).toBe('6279b67c');
  });

  it('builds the rows url with only the filters that are set', () => {
    expect(rowsUrl('abc', { page: 2, perPage: 50 })).toBe('/api/imports/abc/rows?page=2&per_page=50');
    expect(rowsUrl('abc', { page: 1, perPage: 50, action: 'skip', reason: 'invalid_email' })).toBe(
      '/api/imports/abc/rows?page=1&per_page=50&action=skip&reason=invalid_email',
    );
    expect(rejectsUrl('abc')).toBe('/api/imports/abc/rejects.csv');
  });

  it('turns the server error body into an ApiError', async () => {
    respond(409, { error: { code: 'import_busy', message: 'Another import is running.' } });

    const error = await applyImport('abc').catch((e: unknown) => e);

    expect(error).toBeInstanceOf(ApiError);
    expect(error).toMatchObject({ status: 409, code: 'import_busy', message: 'Another import is running.' });
  });

  it('gives a readable message when the answer is not JSON', async () => {
    respond(502, undefined);

    await expect(fetchRows('abc', { page: 1, perPage: 10 })).rejects.toMatchObject({
      status: 502,
      message: 'The server answered with status 502.',
    });
  });

  it('explains a network failure', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('failed')));

    await expect(applyImport('abc')).rejects.toMatchObject({ code: 'network' });
  });

  it('sends the file as multipart form data and returns the upload', async () => {
    respond(201, { token: 't', file_name: 'a.csv', unknown_columns: [], summary: { rows: 1 } });

    const upload = await uploadFile(new File(['x'], 'a.csv'));

    const [path, init] = vi.mocked(fetch).mock.calls[0] ?? [];
    expect(path).toBe('/api/imports');
    expect((init as RequestInit).method).toBe('POST');
    expect((init as RequestInit).body).toBeInstanceOf(FormData);
    expect(upload.token).toBe('t');
  });

  it('unwraps the apply result', async () => {
    respond(200, { result: { rows: 3, created: 3 } });

    await expect(applyImport('abc')).resolves.toMatchObject({ rows: 3, created: 3 });
  });
});
