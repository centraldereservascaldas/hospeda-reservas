import assert from 'node:assert/strict';
import test, { afterEach } from 'node:test';
import { JSDOM } from 'jsdom';
import type { DirectBookingOrderSummary } from '../src/services/checkoutApi';

const dom = new JSDOM('<!doctype html><html><head></head><body></body></html>', {
  url: 'http://localhost/',
});
Object.assign(globalThis, {
  window: dom.window,
  document: dom.window.document,
  HTMLElement: dom.window.HTMLElement,
  Element: dom.window.Element,
  Node: dom.window.Node,
});

const React = (await import('react')).default;
const { render, fireEvent, cleanup, waitFor } = await import('@testing-library/react');
const { MeasurementPreferences } = await import('../src/components/MeasurementPreferences.tsx');

const { loadGtmIfConsented, readMeasurementConsent, saveMeasurementConsent } =
  await import('../src/utils/measurementConsent.ts');
const { emitConfirmedPurchase, emitFunnelEvent, emitPaymentAttemptStatus, emitViewItemList } =
  await import('../src/utils/measurementEvents.ts');

afterEach(() => {
  cleanup();
  window.localStorage.clear();
  document.head.innerHTML = '';
  delete (window as Window & { dataLayer?: unknown[] }).dataLayer;
  delete (window as Window & { __crcnConsentModeDefaultSet?: boolean }).__crcnConsentModeDefaultSet;
});

test('defaults to no consent and persists refusal', () => {
  assert.equal(readMeasurementConsent(), null);
  saveMeasurementConsent({ analytics: false, advertising: false });
  assert.deepEqual(readMeasurementConsent(), { analytics: false, advertising: false });
  assert.equal((window as Window & { dataLayer?: unknown[] }).dataLayer, undefined);
  assert.equal(loadGtmIfConsented(readMeasurementConsent()!, 'GTM-ABC123'), false);
  assert.equal(document.querySelector('script'), null);
});

test('requires both choices and valid GTM ID, then inserts a single script', () => {
  assert.equal(loadGtmIfConsented({ analytics: true, advertising: false }, 'GTM-ABC123'), false);
  assert.equal(loadGtmIfConsented({ analytics: true, advertising: true }, 'invalid'), false);
  assert.equal(loadGtmIfConsented({ analytics: true, advertising: true }, 'GTM-ABC123'), true);
  assert.equal(loadGtmIfConsented({ analytics: true, advertising: true }, 'GTM-ABC123'), true);
  assert.equal(document.querySelectorAll('#crcn-gtm-script').length, 1);
  assert.equal(
    document.querySelector<HTMLScriptElement>('#crcn-gtm-script')?.src,
    'https://www.googletagmanager.com/gtm.js?id=GTM-ABC123',
  );

  const dataLayer = (window as Window & { dataLayer?: unknown[] }).dataLayer!;
  const gtagCommands = dataLayer.filter(
    (entry): entry is ArrayLike<unknown> =>
      typeof entry === 'object' && entry !== null && 'length' in entry,
  );
  assert.deepEqual(
    gtagCommands.map((entry) => [entry[0], entry[1], entry[2]]),
    [
      [
        'consent',
        'default',
        {
          analytics_storage: 'denied',
          ad_storage: 'denied',
          ad_user_data: 'denied',
          ad_personalization: 'denied',
        },
      ],
      [
        'consent',
        'update',
        {
          analytics_storage: 'granted',
          ad_storage: 'granted',
          ad_user_data: 'granted',
          ad_personalization: 'granted',
        },
      ],
    ],
  );
  assert.equal(dataLayer[0], gtagCommands[0]);
  assert.equal(dataLayer.indexOf(gtagCommands[1] as unknown), 1);
  const lastDataLayerEntry = dataLayer[dataLayer.length - 1] as { event?: string };
  assert.equal(lastDataLayerEntry.event, 'gtm.js');
});

test('configures the current GA property to decorate links to the hosted Stays checkout', () => {
  assert.equal(
    loadGtmIfConsented({ analytics: true, advertising: true }, 'GTM-ABC123', 'G-ZH6XYXQV91'),
    true,
  );
  assert.equal(
    document.querySelector<HTMLScriptElement>('#crcn-google-tag-script')?.src,
    'https://www.googletagmanager.com/gtag/js?id=G-ZH6XYXQV91',
  );

  const commands = (window as Window & { dataLayer?: unknown[] }).dataLayer!.filter(
    (entry): entry is ArrayLike<unknown> =>
      typeof entry === 'object' && entry !== null && 'length' in entry,
  );
  const config = commands.find((entry) => entry[0] === 'config');
  assert.deepEqual(
    [config?.[0], config?.[1], config?.[2]],
    [
      'config',
      'G-ZH6XYXQV91',
      {
        linker: {
          domains: ['centraldereservascaldas.com.br', 'stays.net'],
          accept_incoming: true,
          decorate_forms: true,
        },
      },
    ],
  );
});

test('loads only GA4 when the guest allows analytics but denies advertising', () => {
  assert.equal(
    loadGtmIfConsented({ analytics: true, advertising: false }, 'GTM-ABC123', 'G-ZH6XYXQV91'),
    true,
  );
  assert.ok(document.getElementById('crcn-google-tag-script'));
  assert.equal(document.getElementById('crcn-gtm-script'), null);

  const commands = (window as Window & { dataLayer?: unknown[] }).dataLayer!.filter(
    (entry): entry is ArrayLike<unknown> =>
      typeof entry === 'object' && entry !== null && 'length' in entry,
  );
  const consentUpdate = commands.find((entry) => entry[0] === 'consent' && entry[1] === 'update');
  assert.deepEqual(consentUpdate?.[2], {
    analytics_storage: 'granted',
    ad_storage: 'denied',
    ad_user_data: 'denied',
    ad_personalization: 'denied',
  });
});

test('revocation persists and prevents loading on the next page', () => {
  saveMeasurementConsent({ analytics: true, advertising: true });
  assert.equal(loadGtmIfConsented(readMeasurementConsent()!, 'GTM-ABC123'), true);
  const existingDataLayer = (window as Window & { dataLayer?: Array<Record<string, unknown>> })
    .dataLayer!;
  const existingStartupEvents = existingDataLayer.filter(
    (event) => event.event === 'gtm.js',
  ).length;

  saveMeasurementConsent({ analytics: false, advertising: false });
  assert.deepEqual(readMeasurementConsent(), { analytics: false, advertising: false });
  assert.deepEqual(existingDataLayer[existingDataLayer.length - 1], {
    event: 'crcn_consent_preferences',
    analytics_storage: 'denied',
    ad_storage: 'denied',
    ad_user_data: 'denied',
    ad_personalization: 'denied',
  });
  const gtagUpdates = existingDataLayer.filter((entry) => 'length' in entry) as unknown as Array<
    ArrayLike<unknown>
  >;
  assert.deepEqual(
    [
      gtagUpdates[gtagUpdates.length - 1]?.[0],
      gtagUpdates[gtagUpdates.length - 1]?.[1],
      gtagUpdates[gtagUpdates.length - 1]?.[2],
    ],
    [
      'consent',
      'update',
      {
        analytics_storage: 'denied',
        ad_storage: 'denied',
        ad_user_data: 'denied',
        ad_personalization: 'denied',
      },
    ],
  );
  assert.equal(loadGtmIfConsented(readMeasurementConsent()!, 'GTM-ABC123'), false);
  assert.equal(document.querySelectorAll('#crcn-gtm-script').length, 1);
  assert.equal(
    existingDataLayer.filter((event) => event.event === 'gtm.js').length,
    existingStartupEvents,
  );
});

test('preference UI saves independent choices and restores them when reopened', () => {
  const view = render(React.createElement(MeasurementPreferences, { showReopenButton: true }));
  assert.equal(
    document.activeElement,
    view.getByRole('heading', { name: 'Privacidade e medição' }),
  );
  fireEvent.click(view.getByRole('button', { name: 'Recusar' }));
  assert.deepEqual(readMeasurementConsent(), { analytics: false, advertising: false });
  const reopen = view.getByRole('button', { name: 'Preferências de medição' });
  assert.equal(document.activeElement, reopen);
  fireEvent.click(reopen);
  assert.equal(
    document.activeElement,
    view.getByRole('heading', { name: 'Privacidade e medição' }),
  );
  assert.equal(view.queryByRole('checkbox'), null);
  assert.equal(view.getAllByRole('button').length, 3);
  fireEvent.click(view.getByRole('button', { name: 'Personalizar' }));
  const analytics = view.getByRole('checkbox', { name: 'Analytics (medição de uso)' });
  const advertising = view.getByRole('checkbox', { name: 'Publicidade' });
  assert.equal((analytics as HTMLInputElement).checked, false);
  assert.equal((advertising as HTMLInputElement).checked, false);
  fireEvent.click(analytics);
  fireEvent.click(view.getByRole('button', { name: 'Salvar escolhas' }));
  assert.deepEqual(readMeasurementConsent(), { analytics: true, advertising: false });
  assert.equal(
    document.activeElement,
    view.getByRole('button', { name: 'Preferências de medição' }),
  );

  fireEvent.click(view.getByRole('button', { name: 'Preferências de medição' }));
  fireEvent.click(view.getByRole('button', { name: 'Personalizar' }));
  fireEvent.click(view.getByRole('checkbox', { name: 'Analytics (medição de uso)' }));
  fireEvent.click(view.getByRole('checkbox', { name: 'Publicidade' }));
  fireEvent.click(view.getByRole('button', { name: 'Salvar escolhas' }));
  assert.deepEqual(readMeasurementConsent(), { analytics: false, advertising: true });

  fireEvent.click(view.getByRole('button', { name: 'Preferências de medição' }));
  fireEvent.click(view.getByRole('button', { name: 'Aceitar tudo' }));
  assert.deepEqual(readMeasurementConsent(), { analytics: true, advertising: true });

  fireEvent.click(view.getByRole('button', { name: 'Preferências de medição' }));
  fireEvent.click(view.getByRole('button', { name: 'Recusar' }));
  assert.deepEqual(readMeasurementConsent(), { analytics: false, advertising: false });
});

test('fixed preference panel can scroll within short viewports while inline legal copy stays in flow', () => {
  const fixedView = render(React.createElement(MeasurementPreferences));
  const fixedPanel = fixedView.getByRole('region', { name: 'Privacidade e medição' });
  assert.equal(fixedPanel.hasAttribute('data-dialog-focus-portal'), true);
  assert.match(fixedPanel.className, /max-w-4xl/);
  assert.match(fixedPanel.className, /max-h-\[calc\(100dvh/);
  assert.match(fixedPanel.className, /overflow-y-auto/);
  assert.match(fixedPanel.className, /overscroll-contain/);

  fixedView.unmount();
  const inlineView = render(React.createElement(MeasurementPreferences, { placement: 'inline' }));
  const inlinePanel = inlineView.getByRole('region', { name: 'Privacidade e medição' });
  assert.doesNotMatch(inlinePanel.className, /max-h-|overflow-y-auto|overscroll-contain/);
  assert.equal(inlinePanel.hasAttribute('data-dialog-focus-portal'), false);
});

test('preference panel links only legal documents returned as published', async () => {
  const originalFetch = globalThis.fetch;
  globalThis.fetch = async () =>
    ({
      ok: true,
      json: async () => ({
        pages: [
          {
            slug: 'privacidade',
            path: '/privacidade',
            title: 'Política de privacidade',
            version: '1.0',
            publishedAt: '2026-11-27',
          },
        ],
      }),
    }) as Response;

  try {
    const view = render(React.createElement(MeasurementPreferences));
    await waitFor(() => {
      assert.equal(
        view.getByRole('link', { name: 'Política de privacidade' }).getAttribute('href'),
        '/privacidade',
      );
    });
    assert.equal(view.queryByRole('link', { name: 'Termos de uso' }), null);
  } finally {
    globalThis.fetch = originalFetch;
  }
});

test('single-category consent does not load GTM', () => {
  assert.equal(loadGtmIfConsented({ analytics: true, advertising: false }, 'GTM-ABC123'), false);
  assert.equal(loadGtmIfConsented({ analytics: false, advertising: true }, 'GTM-ABC123'), false);
  assert.equal(document.querySelector('#crcn-gtm-script'), null);
  assert.equal((window as Window & { dataLayer?: unknown[] }).dataLayer, undefined);
});

test('invalid GTM IDs do not initialize consent commands or load a network script', () => {
  assert.equal(loadGtmIfConsented({ analytics: true, advertising: true }, 'G-ABC123'), false);
  assert.equal(loadGtmIfConsented({ analytics: true, advertising: true }, ''), false);
  assert.equal((window as Window & { dataLayer?: unknown[] }).dataLayer, undefined);
  assert.equal(document.querySelector('script[src]'), null);
});

test('blocks Google tags on the Stays code route but allows direct booking and resume routes', () => {
  const consent = { analytics: true, advertising: true };
  window.history.pushState({}, '', `/checkout/${'A'.repeat(5)}`);
  assert.equal(loadGtmIfConsented(consent, 'GTM-ABC123'), false);
  assert.equal(document.querySelector('script[src]'), null);

  window.history.pushState({}, '', `/checkout/${'B'.repeat(40)}`);
  assert.equal(loadGtmIfConsented(consent, 'GTM-ABC123'), true);
  assert.ok(document.getElementById('crcn-gtm-script'));

  window.history.pushState({}, '', '/checkout?accommodation=JQ08G');
  assert.equal(document.getElementById('crcn-gtm-script') !== null, true);
});

test('purchase requires consent, a loaded tag, confirmed payment and a valid BRL total, and emits once', async () => {
  const order: DirectBookingOrderSummary = {
    status: 'confirmado',
    publicReference: 'B'.repeat(40),
    reservationConfirmed: true,
    listingId: 'JQ08G',
    guestName: 'Never sent',
    from: '2026-11-10',
    to: '2026-11-12',
    quoteTotal: '850.00',
    currency: 'BRL',
    paymentStatus: 'approved',
    expiresAt: null,
    createdAt: null,
  };
  assert.equal(await emitConfirmedPurchase(order), false);
  saveMeasurementConsent({ analytics: true, advertising: true });
  assert.equal(await emitConfirmedPurchase(order), false);
  loadGtmIfConsented({ analytics: true, advertising: true }, 'GTM-ABC123');
  assert.equal(await emitConfirmedPurchase({ ...order, status: 'pagamento_pendente' }), false);
  assert.equal(await emitConfirmedPurchase({ ...order, paymentStatus: 'pending' }), false);
  assert.equal(await emitConfirmedPurchase({ ...order, quoteTotal: 'NaN' }), false);
  window.history.pushState({}, '', `/checkout/${order.publicReference}`);
  assert.equal(await emitConfirmedPurchase(order), true);
  assert.equal(await emitConfirmedPurchase(order), false);
  assert.equal(
    window.localStorage.getItem(`crcn.purchaseEmitted.v2.${order.publicReference}`),
    null,
  );
  const events =
    (window as Window & { dataLayer?: Array<Record<string, unknown>> }).dataLayer ?? [];
  const purchases = events.filter((event) => event.event === 'purchase');
  assert.equal(purchases.length, 1);
  assert.match(String(purchases[0]?.transaction_id), /^crcn_[a-f0-9]{64}$/);
  assert.notEqual(purchases[0]?.transaction_id, order.publicReference);
  assert.deepEqual(
    { ...purchases[0], transaction_id: undefined },
    {
      event: 'purchase',
      transaction_id: undefined,
      currency: 'BRL',
      value: 850,
      items: [{ item_id: 'JQ08G' }],
    },
  );
});

test('purchase fails closed when cryptographic hashing is unavailable or rejects', async () => {
  const order: DirectBookingOrderSummary = {
    status: 'confirmado',
    publicReference: 'C'.repeat(40),
    reservationConfirmed: true,
    listingId: 'JQ08G',
    guestName: 'Never sent',
    from: '2026-11-10',
    to: '2026-11-12',
    quoteTotal: '850.00',
    currency: 'BRL',
    paymentStatus: 'approved',
    expiresAt: null,
    createdAt: null,
  };
  saveMeasurementConsent({ analytics: true, advertising: true });
  loadGtmIfConsented({ analytics: true, advertising: true }, 'GTM-ABC123');
  const originalCrypto = Object.getOwnPropertyDescriptor(globalThis, 'crypto');
  try {
    Object.defineProperty(globalThis, 'crypto', { configurable: true, value: undefined });
    assert.equal(await emitConfirmedPurchase(order), false);
    Object.defineProperty(globalThis, 'crypto', {
      configurable: true,
      value: {
        subtle: {
          digest: async () => {
            throw new Error('unavailable');
          },
        },
      },
    });
    assert.equal(await emitConfirmedPurchase(order), false);
    const events =
      (window as Window & { dataLayer?: Array<Record<string, unknown>> }).dataLayer ?? [];
    assert.equal(events.filter((event) => event.event === 'purchase').length, 0);
  } finally {
    if (originalCrypto) Object.defineProperty(globalThis, 'crypto', originalCrypto);
  }
});

test('funnel events require consent and a loaded tag, validate item IDs and omit free text', () => {
  assert.equal(emitFunnelEvent({ event: 'search', has_dates: true, guests: 2 }), false);
  saveMeasurementConsent({ analytics: true, advertising: true });
  assert.equal(emitFunnelEvent({ event: 'search', has_dates: true, guests: 2 }), false);
  loadGtmIfConsented({ analytics: true, advertising: true }, 'GTM-ABC123');
  window.history.pushState({}, '', '/checkout/ZX91K');
  assert.equal(emitFunnelEvent({ event: 'search', has_dates: true, guests: 2 }), false);
  window.history.pushState({}, '', '/');
  assert.equal(emitFunnelEvent({ event: 'search', has_dates: true, guests: 2 }), true);
  assert.equal(emitFunnelEvent({ event: 'view_item', items: [{ item_id: 'JQ08G' }] }), true);
  assert.equal(emitFunnelEvent({ event: 'begin_checkout', items: [{ item_id: 'JQ08G' }] }), true);
  assert.equal(
    emitFunnelEvent({
      event: 'add_payment_info',
      payment_type: 'pix',
      checkout_type: 'new_booking',
    }),
    true,
  );
  assert.equal(
    emitFunnelEvent({ event: 'view_item', items: [{ item_id: 'bad/email@example.test' }] }),
    false,
  );
  const events =
    (window as Window & { dataLayer?: Array<Record<string, unknown>> }).dataLayer ?? [];
  assert.deepEqual(
    events.filter((event) =>
      ['search', 'view_item', 'begin_checkout', 'add_payment_info'].includes(String(event.event)),
    ),
    [
      { event: 'search', has_dates: true, guests: 2 },
      { event: 'view_item', items: [{ item_id: 'JQ08G' }] },
      { event: 'begin_checkout', items: [{ item_id: 'JQ08G' }] },
      { event: 'add_payment_info', payment_type: 'pix', checkout_type: 'new_booking' },
    ],
  );
});

test('confirmed existing reservation payment uses the authoritative payment method', async () => {
  const order: DirectBookingOrderSummary = {
    status: 'confirmado',
    origin: 'stays_existing',
    publicReference: 'D'.repeat(40),
    reservationConfirmed: true,
    listingId: 'JQ08G',
    guestName: 'Never sent',
    from: '2026-11-10',
    to: '2026-11-12',
    quoteTotal: '850.00',
    currency: 'BRL',
    paymentStatus: 'approved',
    expiresAt: null,
    createdAt: null,
  };
  saveMeasurementConsent({ analytics: true, advertising: true });
  loadGtmIfConsented({ analytics: true, advertising: true }, 'GTM-ABC123');
  assert.equal(await emitConfirmedPurchase(order), false);
  assert.equal(await emitConfirmedPurchase(order, 'pix'), true);
  const events =
    (window as Window & { dataLayer?: Array<Record<string, unknown>> }).dataLayer ?? [];
  const payment = events.find((event) => event.event === 'existing_reservation_payment');
  assert.equal(payment?.payment_type, 'pix');
  assert.equal(payment?.value, 850);
  assert.notEqual(payment?.transaction_id, order.publicReference);
});

test('payment attempt status is authoritative, minimal and deduplicated', async () => {
  const order: DirectBookingOrderSummary = {
    status: 'pagamento_pendente',
    publicReference: 'E'.repeat(40),
    reservationConfirmed: false,
    listingId: 'JQ08G',
    guestName: 'Never sent',
    from: '2026-11-10',
    to: '2026-11-12',
    quoteTotal: '850.00',
    currency: 'BRL',
    paymentStatus: 'pending',
    expiresAt: null,
    createdAt: null,
  };
  const attempt = {
    status: 'pending' as const,
    method: 'pix' as const,
    amount: '850.00',
    currency: 'BRL' as const,
    expiresAt: '2026-11-30T12:00:00.000Z',
    paidAt: null,
    pix: null,
  };
  saveMeasurementConsent({ analytics: true, advertising: true });
  loadGtmIfConsented({ analytics: true, advertising: true }, 'GTM-ABC123');
  assert.equal(await emitPaymentAttemptStatus(order, attempt), true);
  assert.equal(await emitPaymentAttemptStatus(order, attempt), false);
  const events =
    (window as Window & { dataLayer?: Array<Record<string, unknown>> }).dataLayer ?? [];
  const statusEvents = events.filter((event) => event.event === 'checkout_payment_status');
  assert.deepEqual(statusEvents, [
    {
      event: 'checkout_payment_status',
      checkout_type: 'new_booking',
      payment_type: 'pix',
      payment_attempt_status: 'pending',
    },
  ]);
});

test('view_item_list requires a nonempty safe list, consent and GTM', () => {
  assert.equal(emitViewItemList(['JQ08G', 'LG02J']), false);
  saveMeasurementConsent({ analytics: true, advertising: true });
  assert.equal(emitViewItemList(['JQ08G', 'LG02J']), false);
  loadGtmIfConsented({ analytics: true, advertising: true }, 'GTM-ABC123');

  assert.equal(emitViewItemList([]), false);
  assert.equal(emitViewItemList(['JQ08G', 'guest@example.test']), false);
  assert.equal(emitViewItemList(['JQ08G', 'LG02J']), true);

  const events =
    (window as Window & { dataLayer?: Array<Record<string, unknown>> }).dataLayer ?? [];
  assert.deepEqual(
    events.filter((event) => event.event === 'view_item_list'),
    [
      {
        event: 'view_item_list',
        items: [{ item_id: 'JQ08G' }, { item_id: 'LG02J' }],
      },
    ],
  );
});
