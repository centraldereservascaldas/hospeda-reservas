import assert from 'node:assert/strict';
import test from 'node:test';
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'http://localhost' });
Object.assign(globalThis, {
  window: dom.window,
  document: dom.window.document,
  HTMLElement: dom.window.HTMLElement,
  Element: dom.window.Element,
  Node: dom.window.Node,
  getComputedStyle: dom.window.getComputedStyle,
});

const React = (await import('react')).default;
const { render, fireEvent, cleanup, screen } = await import('@testing-library/react');
const { AffiliateRequests } = await import('../src/components/admin/AffiliateRequests.tsx');

test('reviews documents and confirms the commission before approving a request', async (t) => {
  const writes: { path: string; body: unknown }[] = [];
  let approved = false;
  t.mock.method(
    globalThis,
    'fetch',
    async (input: Parameters<typeof fetch>[0], init?: Parameters<typeof fetch>[1]) => {
      const path = String(input);
      if (path === '/api/auth/csrf') return new Response(null, { status: 204 });
      if (init?.method === 'POST') {
        writes.push({ path, body: JSON.parse(String(init.body)) });
        approved = true;
        return Response.json({ success: true });
      }
      return Response.json({
        accounts: approved
          ? []
          : [
              {
                user_id: 'test-id',
                full_name: 'Pessoa Exemplo',
                created_at: '2026-12-16T20:00:00Z',
                documentsRequired: true,
                application: {
                  version: 'test-version',
                  profileType: 'company',
                  companyName: 'Empresa Exemplo',
                  promotionChannel: 'Instagram',
                  documentsCurrent: true,
                },
              },
            ],
        hasMore: false,
      });
    },
  );
  t.after(cleanup);
  render(React.createElement(AffiliateRequests));
  fireEvent.click(await screen.findByRole('button', { name: /analisar solicitação/i }));
  assert.ok(screen.getByText('Empresa Exemplo'));
  assert.ok(screen.getByRole('link', { name: /comprovante do CNPJ/i }));
  const approve = screen.getByRole('button', { name: 'Aprovar afiliado' }) as HTMLButtonElement;
  assert.equal(approve.disabled, true);
  fireEvent.click(screen.getByRole('checkbox', { name: /conferi os documentos/i }));
  fireEvent.change(screen.getByRole('spinbutton', { name: /percentual de comissão/i }), {
    target: { value: '4.25' },
  });
  fireEvent.click(approve);
  assert.equal(writes.length, 0);
  fireEvent.click(screen.getByRole('button', { name: 'Confirmar decisão' }));
  await screen.findByText('Afiliado aprovado.');
  assert.deepEqual(writes, [
    {
      path: '/api/owner/admin/affiliates/test-id/approve',
      body: {
        commissionBasisPoints: 425,
        applicationVersion: 'test-version',
        documentsReviewed: true,
      },
    },
  ]);
});
