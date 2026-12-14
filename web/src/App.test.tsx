// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { App } from './App';

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

const summary = {
  applied: false,
  rows: 1,
  actions: { create: 0, update: 1, unchanged: 0, skip: 0, conflict: 0 },
  reasons: { ok: 1 },
  suspensions: 1,
  fingerprint: 'x',
  warnings: [],
};

test('shows what will change before apply, and drops the preview when an option changes', async () => {
  vi.stubGlobal('fetch', vi.fn(async (url: string) => {
    const body = url === '/api/imports'
      ? {
          id: 'abc',
          filename: 'a.csv',
          suspendMissing: true,
          summary,
          suspensions: [{ email: 'bo@x.com', course_code: 'CS101', role: 'student' }],
        }
      : {
          rows: [{ line: 1, action: 'update', reason: 'ok', detail: '', changes: { role: ['student', 'teacher'] }, raw: {} }],
          total: 1,
          page: 1,
          pageSize: 100,
        };
    return new Response(JSON.stringify(body), { status: 200 });
  }));

  const { container } = render(<App />);
  fireEvent.change(container.querySelector('input[type=file]') as HTMLInputElement, {
    target: { files: [new File(['x'], 'a.csv')] },
  });
  fireEvent.click(screen.getByRole('button', { name: 'Preview' }));

  expect(await screen.findByText('teacher')).toBeTruthy();
  expect(screen.getByText(/bo@x\.com/)).toBeTruthy();
  expect(screen.getByRole('button', { name: 'Apply: 0 create, 1 update, 1 suspend' })).toBeTruthy();

  fireEvent.click(screen.getByRole('checkbox'));
  expect(screen.queryByRole('button', { name: /^Apply/ })).toBeNull();
});
