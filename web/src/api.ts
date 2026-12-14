export type Action = 'create' | 'update' | 'unchanged' | 'skip' | 'conflict';

export const ACTIONS: Action[] = ['create', 'update', 'unchanged', 'skip', 'conflict'];

export interface Summary {
  applied: boolean;
  rows: number;
  actions: Record<Action, number>;
  reasons: Record<string, number>;
  suspensions: number;
  fingerprint: string;
  warnings: string[];
}

export interface Preview {
  id: string;
  filename: string;
  suspendMissing: boolean;
  summary: Summary;
  suspensions: { email: string; course_code: string; role: string }[];
}

export interface Row {
  line: number;
  action: Action;
  reason: string;
  detail: string;
  changes: Record<string, [string, string]>;
  raw: Record<string, string>;
}

export interface Page {
  rows: Row[];
  total: number;
  page: number;
  pageSize: number;
}

async function request<T>(url: string, init?: RequestInit): Promise<T> {
  let response: Response;
  try {
    response = await fetch(url, init);
  } catch {
    throw new Error('Cannot reach the server.');
  }
  const body: unknown = await response.json().catch(() => null);
  if (!response.ok || body === null) {
    const message = (body as { error?: { message?: string } } | null)?.error?.message;
    throw new Error(message ?? `The server returned an error (${response.status}).`);
  }
  return body as T;
}

export function createPreview(file: File, suspendMissing: boolean): Promise<Preview> {
  const form = new FormData();
  form.set('file', file);
  form.set('suspend_missing', suspendMissing ? '1' : '0');
  return request<Preview>('/api/imports', { method: 'POST', body: form });
}

export function fetchRows(id: string, action: string, reason: string, page: number): Promise<Page> {
  const query = new URLSearchParams({ action, reason, page: String(page) });
  return request<Page>(`/api/imports/${id}/rows?${query}`);
}

export function applyImport(id: string): Promise<{ summary: Summary }> {
  return request<{ summary: Summary }>(`/api/imports/${id}/apply`, { method: 'POST' });
}

export const rejectsUrl = (id: string): string => `/api/imports/${id}/rejects.csv`;
