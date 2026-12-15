import assert from 'node:assert/strict';
import test, { afterEach } from 'node:test';
import type { OwnerDashboardData } from '../src/services/crcnBackendApi.ts';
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
const { render, fireEvent, cleanup, waitFor, within } = await import('@testing-library/react');
const { HostDashboardView } = await import('../src/components/owner/HostDashboardView.tsx');
const { OwnerAccessAdminView } = await import('../src/components/owner/OwnerAccessAdminView.tsx');
const { crcnBackendApi } = await import('../src/services/crcnBackendApi.ts');

afterEach(() => {
  cleanup();
  document.body.innerHTML = '';
});

test('owner dashboard exposes the selected section and announces loading', () => {
  const originalGetOwnerDashboard = crcnBackendApi.getOwnerDashboard;
  crcnBackendApi.getOwnerDashboard = async () => new Promise(() => {});
  try {
    const { getByRole } = render(
      React.createElement(HostDashboardView, { identityId: 'test-token' }),
    );

    const navigation = getByRole('navigation', { name: 'Seções do painel do proprietário' });
    const overview = getByRole('button', { name: 'Visão geral' });
    const calendar = getByRole('button', { name: 'Calendário' });
    const loading = getByRole('status');

    assert.ok(navigation);
    assert.match(navigation.className, /grid-cols-2/);
    assert.match(navigation.className, /sm:flex/);
    assert.match(navigation.className, /sm:overflow-x-auto/);
    assert.match(overview.className, /min-h-11/);
    assert.match(calendar.className, /min-h-11/);
    for (const label of [
      'Visão geral',
      'Minhas propriedades',
      'Reservas feitas',
      'Calendário',
      'Contabilidade',
    ]) {
      const sectionButton = getByRole('button', { name: label });
      assert.match(sectionButton.className, /min-h-14/);
      assert.match(sectionButton.className, /min-w-0/);
      assert.match(sectionButton.className, /sm:min-h-11/);
    }
    assert.equal(overview.getAttribute('aria-pressed'), 'true');
    assert.equal(loading.textContent, 'Carregando dados da Stays…');
    assert.equal(loading.getAttribute('aria-live'), 'polite');

    fireEvent.click(calendar);
    assert.equal(calendar.getAttribute('aria-pressed'), 'true');
    assert.equal(overview.getAttribute('aria-pressed'), 'false');
  } finally {
    crcnBackendApi.getOwnerDashboard = originalGetOwnerDashboard;
  }
});

test('calendar reduces mobile cell height and exposes reservation status to assistive technology', async (context) => {
  context.mock.timers.enable({ apis: ['Date'], now: new Date('2026-10-15T12:00:00Z') });
  const originalGetOwnerDashboard = crcnBackendApi.getOwnerDashboard;
  crcnBackendApi.getOwnerDashboard = async () => ({
    period: { from: '2026-10-01', to: '2026-10-31' },
    ownerName: 'Fixture QA',
    totals: { debit: 0, credit: 1200 },
    properties: [
      {
        staysListingId: 'LZ-101',
        title: 'Apartamento Lago Azul',
        image: '',
        debit: 0,
        credit: 1200,
      },
    ],
    entries: [],
    reservations: [
      {
        id: 'reservation-1',
        code: 'QA-001',
        listingId: 'LZ-101',
        propertyTitle: 'Apartamento Lago Azul',
        propertyImage: '',
        guestName: 'Hóspede Fixture',
        checkIn: '2026-10-20',
        checkOut: '2026-10-23',
        status: 'confirmed',
        paymentStatus: 'unknown',
        total: 1200,
        currency: 'BRL',
        nights: 3,
      },
    ],
  });
  try {
    const { getByRole, container } = render(
      React.createElement(HostDashboardView, { identityId: 'test-token' }),
    );
    await new Promise((resolve) => setTimeout(resolve, 0));
    fireEvent.click(getByRole('button', { name: 'Calendário' }));

    const calendar = container.querySelector('.grid-cols-7');
    assert.ok(calendar);
    assert.match(calendar.children[7].className, /min-h-16/);
    const reservationIndicator = calendar.querySelector('[role="img"]');
    assert.equal(
      reservationIndicator?.getAttribute('aria-label'),
      'Apartamento Lago Azul · Confirmada',
    );
    const calendarLegend = getByRole('list', { name: 'Legenda do calendário de reservas' });
    assert.match(
      calendarLegend.textContent || '',
      /Confirmada.*Cancelada.*Bloqueio ou outro estado/,
    );
    assert.equal(calendarLegend.querySelectorAll('li').length, 3);
    const desktopReservation = calendar.querySelector('[title^="Apartamento Lago Azul"]');
    assert.ok(desktopReservation);
    assert.match(desktopReservation.className, /text-xs/);
  } finally {
    crcnBackendApi.getOwnerDashboard = originalGetOwnerDashboard;
  }
});

test('accounting uses readable stacked property summaries on narrow screens', async () => {
  const originalGetOwnerDashboard = crcnBackendApi.getOwnerDashboard;
  crcnBackendApi.getOwnerDashboard = async () => ({
    period: { from: '2026-10-01', to: '2026-10-31' },
    ownerName: 'Fixture QA',
    totals: { debit: 250, credit: 1200 },
    properties: [
      {
        staysListingId: 'LZ-101',
        title: 'Apartamento Lago Azul',
        image: '',
        debit: 250,
        credit: 1200,
      },
    ],
    reservations: [],
    entries: [],
  });
  try {
    const { getByRole, container } = render(
      React.createElement(HostDashboardView, { identityId: 'test-token' }),
    );
    await new Promise((resolve) => setTimeout(resolve, 0));
    fireEvent.click(getByRole('button', { name: 'Contabilidade' }));

    const mobileSummaries = container.querySelector('.sm\\:hidden');
    const desktopTable = container.querySelector('table');
    assert.ok(mobileSummaries?.textContent?.includes('Apartamento Lago Azul'));
    assert.ok(mobileSummaries?.textContent?.includes('R$ 1.200,00'));
    assert.ok(mobileSummaries?.textContent?.includes('R$ 250,00'));
    assert.match(desktopTable?.parentElement?.className || '', /sm:block/);
  } finally {
    crcnBackendApi.getOwnerDashboard = originalGetOwnerDashboard;
  }
});

test('owner reviewer sees approval queue without loading payment operations', async () => {
  const originalGetRequests = crcnBackendApi.getOwnerAccessRequests;
  const originalGetOrders = crcnBackendApi.getDirectBookingOperationsOrders;
  let operationCalls = 0;
  crcnBackendApi.getOwnerAccessRequests = async () => [];
  crcnBackendApi.getDirectBookingOperationsOrders = async () => {
    operationCalls += 1;
    throw new Error('payment operations must remain private');
  };
  try {
    const { getByText, queryByText } = render(
      React.createElement(OwnerAccessAdminView, {
        identityId: 'reviewer-token',
        canManagePayments: false,
      }),
    );
    await waitFor(() => assert.ok(getByText('Nenhuma solicitação pendente')));
    assert.equal(operationCalls, 0);
    assert.equal(queryByText('Itens que precisam de ação'), null);
  } finally {
    crcnBackendApi.getOwnerAccessRequests = originalGetRequests;
    crcnBackendApi.getDirectBookingOperationsOrders = originalGetOrders;
  }
});

test('owner admin refresh actions and pagination have mobile touch targets', async () => {
  const originalGetRequests = crcnBackendApi.getOwnerAccessRequests;
  const originalGetOrders = crcnBackendApi.getDirectBookingOperationsOrders;
  crcnBackendApi.getOwnerAccessRequests = async () => [];
  crcnBackendApi.getDirectBookingOperationsOrders = async () => ({
    orders: [],
    unmatchedWebhooks: [],
    unmatchedWebhookTotal: 0,
    unmatchedWebhookCurrentPage: 1,
    unmatchedWebhookLastPage: 1,
    currentPage: 1,
    lastPage: 0,
    total: 0,
  });
  try {
    const { findByRole } = render(
      React.createElement(OwnerAccessAdminView, {
        identityId: 'test-token',
        canManagePayments: true,
      }),
    );
    const refresh = await findByRole('button', { name: 'Atualizar fila' });
    assert.match(refresh.className, /min-h-11/);
    assert.match(refresh.className, /focus-visible:outline/);
  } finally {
    crcnBackendApi.getOwnerAccessRequests = originalGetRequests;
    crcnBackendApi.getDirectBookingOperationsOrders = originalGetOrders;
  }
});

test('owner admin operations cards wrap long guest and integration identifiers on mobile', async () => {
  const originalGetRequests = crcnBackendApi.getOwnerAccessRequests;
  const originalGetOrders = crcnBackendApi.getDirectBookingOperationsOrders;
  crcnBackendApi.getOwnerAccessRequests = async () => [];
  crcnBackendApi.getDirectBookingOperationsOrders = async () => ({
    orders: [
      {
        id: 'order-fixture',
        lagoa: { date: '2026-10-21', quantity: 2, totalCents: 18000, issued: false },
        publicReference: '0123456789abcdef',
        status: 'atencao_operacional',
        listingId: 'listing-fixture',
        from: '2026-10-20',
        to: '2026-10-22',
        guestName: 'Pessoa de teste',
        guestEmail: 'guest-with-a-very-long-unbroken-address@example.invalid',
        quoteTotal: '850.00',
        currency: 'BRL',
        paymentStatus: null,
        paymentMethod: null,
        gatewayPaymentId: 'payment_identifier_with_a_very_long_unbroken_value_123456789',
        staysReservationId: null,
        paymentApprovedWithoutConfirmedReservation: false,
        latePaymentAfterHold: false,
        staysActionFailed: false,
        confirmationEmail: null,
        staysCancellationConfirmed: false,
        gatewayRefundConfirmed: false,
        manualCancellationReview: null,
        manualGatewayRefundReview: null,
        createdAt: null,
        updatedAt: null,
        lastEvent: {
          event:
            'payment_state_changed_during_reservation_release_with_an_extended_event_identifier',
        },
        issue: null,
      },
    ],
    unmatchedWebhooks: [],
    unmatchedWebhookTotal: 0,
    unmatchedWebhookCurrentPage: 1,
    unmatchedWebhookLastPage: 1,
    currentPage: 1,
    lastPage: 1,
    total: 1,
  });
  try {
    const {
      findByText,
      findByText: findText,
      getByRole,
      container,
    } = render(
      React.createElement(OwnerAccessAdminView, {
        identityId: 'test-token',
        canManagePayments: true,
      }),
    );
    await findByText('Pessoa de teste');
    const email = await findText('guest-with-a-very-long-unbroken-address@example.invalid');
    const paymentId = await findText(/payment_identifier_with_a_very_long/);
    const eventSummary = container.querySelector('p.break-words');

    assert.match(email.className, /break-all/);
    assert.match(paymentId.closest('p')?.className || '', /break-all/);
    assert.match(eventSummary?.className || '', /overflow-wrap:anywhere/);
    fireEvent.click(getByRole('button', { name: 'Ver ingressos Lagoa' }));
    await findByText('Conferir emissão no TravelXS');
    await findByText(/2 × Lagoa · 21\/10\/2026 · R.*180,00/);
    fireEvent.click(getByRole('button', { name: 'Voltar à fila de conferência' }));
    await findText(/payment_identifier_with_a_very_long/);
  } finally {
    crcnBackendApi.getOwnerAccessRequests = originalGetRequests;
    crcnBackendApi.getDirectBookingOperationsOrders = originalGetOrders;
  }
});

test('settled deposit in operations does not assert an unpaid balance', async () => {
  const originalGetRequests = crcnBackendApi.getOwnerAccessRequests;
  const originalGetOrders = crcnBackendApi.getDirectBookingOperationsOrders;
  crcnBackendApi.getOwnerAccessRequests = async () => [];
  crcnBackendApi.getDirectBookingOperationsOrders = async () => ({
    orders: [
      {
        id: 'order-fixture',
        publicReference: '0123456789abcdef',
        status: 'entrada_conciliada',
        listingId: 'listing-fixture',
        from: '2026-10-20',
        to: '2026-10-22',
        guestName: 'Pessoa de teste',
        guestEmail: 'guest-with-a-very-long-unbroken-address@example.invalid',
        quoteTotal: '850.00',
        currency: 'BRL',
        paymentStatus: 'approved',
        paymentMethod: null,
        gatewayPaymentId: 'payment_identifier_with_a_very_long_unbroken_value_123456789',
        staysReservationId: null,
        existingDepositReviewRequired: true,
        paymentApprovedWithoutConfirmedReservation: false,
        latePaymentAfterHold: false,
        staysActionFailed: false,
        confirmationEmail: null,
        staysCancellationConfirmed: false,
        gatewayRefundConfirmed: false,
        manualCancellationReview: null,
        manualGatewayRefundReview: null,
        createdAt: null,
        updatedAt: null,
        lastEvent: {
          event:
            'payment_state_changed_during_reservation_release_with_an_extended_event_identifier',
        },
        issue: null,
      },
    ],
    unmatchedWebhooks: [],
    unmatchedWebhookTotal: 0,
    unmatchedWebhookCurrentPage: 1,
    unmatchedWebhookLastPage: 1,
    currentPage: 1,
    lastPage: 1,
    total: 1,
  });
  try {
    const { findByText, queryByText } = render(
      React.createElement(OwnerAccessAdminView, {
        identityId: 'test-token',
        canManagePayments: true,
      }),
    );
    assert.ok(await findByText('Entrada registrada'));
    assert.ok(
      await findByText(
        'A entrada está em conferência. Verifique o pagamento e o lançamento na Stays.',
      ),
    );
    assert.equal(queryByText(/saldo pendente/i), null);
    assert.equal(queryByText(/Pagamento aprovado sem reserva confirmada/i), null);
  } finally {
    crcnBackendApi.getOwnerAccessRequests = originalGetRequests;
    crcnBackendApi.getDirectBookingOperationsOrders = originalGetOrders;
  }
});

test('owner access search exposes touch-sized, announced selections without approving them', async () => {
  const originalGetRequests = crcnBackendApi.getOwnerAccessRequests;
  const originalGetOrders = crcnBackendApi.getDirectBookingOperationsOrders;
  const originalSearchOwners = crcnBackendApi.searchStaysOwners;
  crcnBackendApi.getOwnerAccessRequests = async () => [
    {
      userId: 'user-fixture',
      fullName: 'Pessoa de teste',
      email: 'qa@example.invalid',
      requestedAt: '2026-10-19T12:00:00Z',
    },
  ];
  crcnBackendApi.getDirectBookingOperationsOrders = async () => ({
    orders: [],
    unmatchedWebhooks: [],
    unmatchedWebhookTotal: 0,
    unmatchedWebhookCurrentPage: 1,
    unmatchedWebhookLastPage: 1,
    currentPage: 1,
    lastPage: 0,
    total: 0,
  });
  crcnBackendApi.searchStaysOwners = async () => [
    { id: 'stays-owner-fixture', name: 'Proprietário de teste', propertyCount: 2 },
  ];
  try {
    const { findByLabelText, findByRole, getByRole } = render(
      React.createElement(OwnerAccessAdminView, {
        identityId: 'test-token',
        canManagePayments: true,
      }),
    );
    const search = await findByLabelText('Localizar cadastro na Stays');
    assert.match(search.className, /min-h-11/);
    fireEvent.change(search, { target: { value: 'qa' } });

    const ownerOption = await findByRole('radio', { name: /Proprietário de teste/ });
    assert.equal((ownerOption as HTMLInputElement).checked, false);
    assert.match(ownerOption.parentElement?.className || '', /min-h-11/);
    assert.match(ownerOption.parentElement?.className || '', /focus-within:outline/);
    assert.ok(ownerOption.parentElement?.textContent?.includes('2 imóvel(is)'));

    fireEvent.click(ownerOption);
    assert.equal((ownerOption as HTMLInputElement).checked, true);

    const identityConfirmation = getByRole('checkbox');
    assert.match(identityConfirmation.className, /h-5 w-5/);
    assert.match(identityConfirmation.parentElement?.className || '', /min-h-11/);

    const approve = getByRole('button', { name: 'Aprovar acesso' });
    assert.equal((approve as HTMLButtonElement).disabled, true);
    assert.match(approve.className, /min-h-11/);
    assert.match(approve.className, /focus-visible:outline/);
  } finally {
    crcnBackendApi.getOwnerAccessRequests = originalGetRequests;
    crcnBackendApi.getDirectBookingOperationsOrders = originalGetOrders;
    crcnBackendApi.searchStaysOwners = originalSearchOwners;
  }
});

test('owner property selector filters dashboard reservations and accounting by listing', async () => {
  const originalGetOwnerDashboard = crcnBackendApi.getOwnerDashboard;
  const checkIn = new Date(Date.now() + 86400000).toISOString().slice(0, 10);
  const checkOut = new Date(Date.now() + 2 * 86400000).toISOString().slice(0, 10);
  const reservations: OwnerDashboardData['reservations'] = [
    {
      id: 'reservation-1',
      code: 'R1',
      listingId: 'listing-1',
      propertyTitle: 'Apartamento 1',
      propertyImage: '',
      guestName: 'Hóspede da unidade 1',
      checkIn,
      checkOut,
      status: 'confirmed',
      paymentStatus: 'paid',
      total: 100,
      currency: 'BRL',
      nights: 1,
    },
    {
      id: 'reservation-2',
      code: 'R2',
      listingId: 'listing-2',
      propertyTitle: 'Apartamento 2',
      propertyImage: '',
      guestName: 'Hóspede da unidade 2',
      checkIn,
      checkOut,
      status: 'confirmed',
      paymentStatus: 'paid',
      total: 200,
      currency: 'BRL',
      nights: 1,
    },
  ];
  const dashboard: OwnerDashboardData = {
    period: { from: '2026-10-01', to: '2026-10-31' },
    ownerName: 'Proprietário',
    totals: { debit: 550, credit: 110 },
    properties: [
      { staysListingId: 'listing-1', title: 'Apartamento 1', image: '', debit: 500, credit: 100 },
      { staysListingId: 'listing-2', title: 'Apartamento 2', image: '', debit: 50, credit: 10 },
    ],
    reservations,
    entries: [],
  };
  crcnBackendApi.getOwnerDashboard = async () => dashboard;

  try {
    const {
      getByRole,
      getByText,
      getAllByText,
      queryByText,
      queryByRole,
      getAllByLabelText,
      queryByLabelText,
    } = render(React.createElement(HostDashboardView, { identityId: 'test-token' }));
    await waitFor(() => getByText('Hóspede da unidade 1'));
    assert.equal(queryByText('Hóspede da unidade 2') !== null, true);
    assert.equal(queryByText('Filtrar propriedades') !== null, false);
    assert.equal(queryByRole('combobox', { name: 'Filtrar propriedades' }), null);
    fireEvent.click(getByRole('button', { name: 'Minhas propriedades' }));
    assert.equal(queryByRole('combobox', { name: 'Filtrar propriedades' }), null);

    fireEvent.click(getByRole('button', { name: 'Reservas feitas' }));
    const propertyFilter = getByRole('combobox', { name: 'Filtrar propriedades' });

    assert.equal((propertyFilter as HTMLSelectElement).options.length, 3);
    assert.ok(getByText('Hóspede da unidade 1'));
    assert.ok(getByText('Hóspede da unidade 2'));
    fireEvent.change(propertyFilter, { target: { value: 'listing-2' } });

    assert.ok(getByText('Hóspede da unidade 2'));
    assert.equal(queryByText('Hóspede da unidade 1'), null);
    fireEvent.click(getByRole('button', { name: 'Contabilidade' }));
    assert.ok(getByRole('combobox', { name: 'Filtrar propriedades' }));
    const table = getByRole('table');
    assert.ok(within(table).getByText('Apartamento 2'));
    assert.equal(within(table).queryByText('Apartamento 1'), null);
    assert.ok(getAllByText('R$ 10,00').length > 0);
    assert.ok(getAllByText('R$ 50,00').length > 0);

    fireEvent.click(getByRole('button', { name: 'Calendário' }));
    assert.equal(queryByRole('combobox', { name: 'Filtrar propriedades' }), null);
    const blockProperty = getByRole('combobox', { name: 'Propriedade' });
    assert.equal((blockProperty as HTMLSelectElement).value, 'listing-1');
    assert.ok(getAllByLabelText(/Apartamento 1 ·/).length > 0);
    assert.equal(queryByLabelText(/Apartamento 2 ·/), null);

    fireEvent.change(blockProperty, { target: { value: 'listing-2' } });
    assert.ok(getAllByLabelText(/Apartamento 2 ·/).length > 0);
    assert.equal(queryByLabelText(/Apartamento 1 ·/), null);
  } finally {
    crcnBackendApi.getOwnerDashboard = originalGetOwnerDashboard;
  }
});
