import assert from 'node:assert/strict';
import test from 'node:test';
import { JSDOM } from 'jsdom';
import { STAYS_NET_APARTMENTS } from '../src/data/staysApartments.ts';

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'http://localhost/' });
Object.assign(globalThis, {
  window: dom.window,
  document: dom.window.document,
  HTMLElement: dom.window.HTMLElement,
  Element: dom.window.Element,
  Node: dom.window.Node,
  getComputedStyle: dom.window.getComputedStyle,
});

const React = (await import('react')).default;
const { render, waitFor, cleanup, fireEvent } = await import('@testing-library/react');
const { createSharedWishlist } = await import('../src/services/sharedWishlistApi.ts');
const { crcnBackendApi } = await import('../src/services/crcnBackendApi.ts');
const { default: SharedWishlistPage } =
  await import('../src/components/account/SharedWishlistPage.tsx');
const { WishlistsView } = await import('../src/components/account/WishlistsView.tsx');

test('creates a guest link and opens its read-only snapshot', async () => {
  const originalFetch = globalThis.fetch;
  const originalGet = crcnBackendApi.getAccommodationById;
  const token = 'a'.repeat(64);
  const property = STAYS_NET_APARTMENTS[0]!;
  globalThis.fetch = async (_input, init) => {
    if (init?.method === 'POST') {
      assert.deepEqual(JSON.parse(String(init.body)), { property_ids: [property.id] });
      return new Response(JSON.stringify({ data: { token } }), { status: 201 });
    }
    return new Response(JSON.stringify({ data: { property_ids: [property.id, 'missing'] } }));
  };
  crcnBackendApi.getAccommodationById = async (id) => (id === property.id ? property : null);
  try {
    assert.equal(await createSharedWishlist([property.id]), `http://localhost/favoritos/${token}`);
    const page = render(React.createElement(SharedWishlistPage, { token }));
    await waitFor(() => assert.ok(page.getByRole('link', { name: /Ver acomodação/ })));
    assert.ok(page.getByText(/1 imóvel não pôde ser carregado/));
    assert.equal(page.queryByRole('button', { name: /Remover/ }), null);
  } finally {
    cleanup();
    globalThis.fetch = originalFetch;
    crcnBackendApi.getAccommodationById = originalGet;
  }
});

test('shows an error for an unavailable shared list', async () => {
  const originalFetch = globalThis.fetch;
  globalThis.fetch = async () => new Response(null, { status: 404 });
  try {
    const page = render(React.createElement(SharedWishlistPage, { token: 'b'.repeat(64) }));
    await waitFor(() =>
      assert.match(page.getByRole('alert').textContent ?? '', /Não foi possível abrir/),
    );
  } finally {
    cleanup();
    globalThis.fetch = originalFetch;
  }
});

test('offers a selectable link when clipboard access is unavailable', async () => {
  const originalFetch = globalThis.fetch;
  const token = 'c'.repeat(64);
  const property = STAYS_NET_APARTMENTS[0]!;
  globalThis.fetch = async () => new Response(JSON.stringify({ data: { token } }), { status: 201 });
  try {
    const page = render(
      React.createElement(WishlistsView, {
        savedProperties: [property],
        savedPropertyIds: [property.id],
        currency: 'BRL',
        onToggleSave: () => {},
        onSelectProperty: () => {},
        onExploreMore: () => {},
        showTotalWithTaxes: true,
      }),
    );
    fireEvent.click(page.getByRole('button', { name: 'Compartilhar lista' }));
    await waitFor(() =>
      assert.equal(
        (page.getByLabelText('Link da lista') as HTMLInputElement).value,
        `http://localhost/favoritos/${token}`,
      ),
    );
    assert.ok(page.getByText(/Copie o endereço/));
  } finally {
    cleanup();
    globalThis.fetch = originalFetch;
  }
});
