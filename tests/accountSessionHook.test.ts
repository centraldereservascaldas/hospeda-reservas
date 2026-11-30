import assert from 'node:assert/strict';
import test, { afterEach } from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'http://localhost' });
Object.assign(globalThis, {
  window: dom.window,
  document: dom.window.document,
  localStorage: dom.window.localStorage,
  HTMLElement: dom.window.HTMLElement,
  Element: dom.window.Element,
  Node: dom.window.Node,
  getComputedStyle: dom.window.getComputedStyle,
});

const { act, cleanup, renderHook, waitFor } = await import('@testing-library/react');
const { useAccountSession } = await import('../src/hooks/useAccountSession.ts');
const originalFetch = globalThis.fetch;

const user = {
  id: 'internal-uuid',
  email: 'guest@example.test',
  name: 'Guest Example',
  email_verified_at: '2026-10-01T00:00:00Z',
  phone: null,
  user_metadata: { full_name: 'Guest Example' },
};

function response(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  });
}

afterEach(() => {
  cleanup();
  localStorage.clear();
  globalThis.fetch = originalFetch;
});

test('restores the Laravel session, handles recovery mode, and reports a pending confirmation', async () => {
  localStorage.setItem('hospeda_pending_email_confirmation', 'true');
  globalThis.fetch = async (input) =>
    String(input).includes('/api/auth/user')
      ? response({ success: true, user })
      : response({ success: true });

  const { result } = renderHook(() =>
    useAccountSession({ initialHash: '#type=recovery', initialAuthCallbackError: '' }),
  );

  await waitFor(() => {
    assert.deepEqual(result.current.accountSession?.user, user);
    assert.equal(result.current.accountModalMode, 'recovery');
    assert.match(result.current.authCallbackNotice, /E-mail confirmado/);
  });
  assert.equal(localStorage.getItem('hospeda_pending_email_confirmation'), null);
});

test('reports a session restore failure and preserves the recovery mode', async () => {
  globalThis.fetch = async () => {
    throw new Error('session unavailable');
  };

  const { result } = renderHook(() =>
    useAccountSession({ initialHash: '#type=recovery', initialAuthCallbackError: '' }),
  );

  await waitFor(() =>
    assert.equal(
      result.current.authCallbackNotice,
      'Não foi possível verificar sua sessão. Tente atualizar a página.',
    ),
  );
  assert.equal(result.current.accountModalMode, 'recovery');
});

test('allows the account modal to update the session after login and logout', async () => {
  globalThis.fetch = async () => response({ success: true });
  const { result } = renderHook(() =>
    useAccountSession({ initialHash: '', initialAuthCallbackError: '' }),
  );
  await waitFor(() => assert.ok(globalThis.fetch));

  act(() => result.current.setAccountSession({ user }));
  assert.equal(result.current.accountSession?.user.id, 'internal-uuid');
  act(() => result.current.setAccountSession(null));
  assert.equal(result.current.accountSession, null);
});
