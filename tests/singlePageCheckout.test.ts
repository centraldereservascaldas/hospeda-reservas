import assert from 'node:assert/strict';
import test, { afterEach } from 'node:test';
import { JSDOM } from 'jsdom';
import { checkoutApi, type CheckoutResumeResponse } from '../src/services/checkoutApi.ts';
import { crcnBackendApi } from '../src/services/crcnBackendApi.ts';
import { STAYS_NET_APARTMENTS } from '../src/data/staysApartments.ts';
import type { CieloSopOptions } from '../src/services/cieloSopSdk.ts';
import { saveCheckoutResumeToken } from '../src/utils/checkoutResumeStorage.ts';

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'http://localhost' });
Object.assign(globalThis, {
  window: dom.window,
  document: dom.window.document,
  HTMLElement: dom.window.HTMLElement,
  Element: dom.window.Element,
  Node: dom.window.Node,
  PopStateEvent: dom.window.PopStateEvent,
  getComputedStyle: dom.window.getComputedStyle,
});
const React = (await import('react')).default;
const { render, fireEvent, cleanup, waitFor } = await import('@testing-library/react');
const { SinglePageCheckout } = await import('../src/components/booking/SinglePageCheckout.tsx');
const { CheckoutEntry } = await import('../src/components/booking/CheckoutEntry.tsx');
const { CheckoutResumePage } = await import('../src/components/booking/CheckoutResumePage.tsx');
const originals = { ...checkoutApi };
const originalWindowTimeout = window.setTimeout;
const originalPrice = crcnBackendApi.calculatePrice;
const originalHostedReadiness = crcnBackendApi.getStaysCheckoutReadiness;
const reference = 'U'.repeat(40);
const bookingData = {
  property: STAYS_NET_APARTMENTS[0]!,
  checkIn: '2026-11-10',
  checkOut: '2026-11-13',
  guests: { adults: 2, children: 0, infants: 0, pets: 0 },
  nights: 3,
  totalAmount: 3001,
  cleaningFee: 0,
  serviceFee: 0,
  discount: 0,
  quote: {
    success: true as const,
    listingId: 'JQ08G',
    nights: 3,
    dailyRate: 1000.33,
    baseTotal: 3001,
    total: 3001,
    cleaningFee: 0,
    serviceFee: 0,
    discount: 0,
    currency: 'BRL' as const,
    feesIncluded: true,
    fees: [],
    source: 'stays-live' as const,
    breakdown: {
      dailyRateText: '3 noites',
      cleaningFeeText: '',
      serviceFeeText: '',
      totalText: 'R$ 3.001,00',
    },
  },
};
const payment = {
  enabled: true,
  methods: ['card'] as Array<'card'>,
  publicKey: null,
  provider: 'cielo_sandbox' as const,
};
const order: CheckoutResumeResponse['order'] = {
  status: 'pre_reservado',
  publicReference: reference,
  reservationConfirmed: false,
  listingId: bookingData.property.id,
  guestName: 'Sandbox Guest',
  from: bookingData.checkIn,
  to: bookingData.checkOut,
  quoteTotal: '3001.00',
  currency: 'BRL',
  paymentStatus: null,
  expiresAt: new Date(Date.now() + 3600000).toISOString(),
  createdAt: null,
};

afterEach(() => {
  window.setTimeout = originalWindowTimeout;
  cleanup();
  Object.assign(checkoutApi, originals);
  crcnBackendApi.calculatePrice = originalPrice;
  crcnBackendApi.getStaysCheckoutReadiness = originalHostedReadiness;
  delete window.bpSop_silentOrderPost;
  window.history.replaceState(null, '', '/');
});

function setup(
  parkTicketsPreviewEnabled = false,
  checkoutPayment: CheckoutResumeResponse['payment'] = payment,
  withResumeRoute = false,
  lagoaSalesEnabled = false,
) {
  checkoutApi.getCheckoutTerms = async () => ({
    kind: 'ready',
    data: {
      success: true,
      terms: { version: 'v1', snapshot: { Cancelamento: 'Condições fictícias do teste.' } },
    },
  });
  checkoutApi.getCheckoutReadiness = async () => ({
    kind: 'ready',
    data: {
      success: true,
      ready: true,
      termsAvailable: true,
      checkoutEnabled: true,
      singlePageCheckoutEnabled: true,
      parkTicketsPreviewEnabled,
      lagoaSalesEnabled,
      payment: checkoutPayment,
    },
  });
  const checkoutProps = {
      bookingData,
      guestPrefill: {
        fullName: 'Sandbox Guest',
        email: 'guest@example.test',
        phone: '11999999999',
      },
      onClose() {},
    };
  function RouteHarness() {
    const [path, setPath] = React.useState(window.location.pathname);
    React.useEffect(() => {
      const update = () => setPath(window.location.pathname);
      window.addEventListener('popstate', update);
      return () => window.removeEventListener('popstate', update);
    }, []);
    return path === `/checkout/${reference}/pagamento-recusado`
      ? React.createElement(CheckoutResumePage, { reference })
      : React.createElement(SinglePageCheckout, checkoutProps);
  }
  return render(withResumeRoute ? React.createElement(RouteHarness) : React.createElement(SinglePageCheckout, checkoutProps));
}

async function fill(view: ReturnType<typeof setup>) {
  await waitFor(() =>
    assert.equal(
      view.getByRole('checkbox', { name: /Li e aceito/ }).hasAttribute('disabled'),
      false,
    ),
  );
  fireEvent.change(view.getByLabelText(/CPF do responsável pela reserva/), { target: { value: '12345678909' } });
  fireEvent.click(view.getByRole('checkbox', { name: /Li e aceito/ }));
  for (const [label, value] of [
    ['Número do cartão', '4111111111111111'],
    ['Validade (MM/AA)', '12/30'],
    ['Código de segurança', '123'],
    ['CPF ou CNPJ do titular', '12345678909'],
  ]) {
    fireEvent.change(view.getByLabelText(label), { target: { value } });
  }
}

test('parcelamento destaca a parcela e mantém o total final para conferência', async () => {
  const view = setup();
  await waitFor(() => assert.ok(view.getByRole('button', { name: /Parcelamento/ })));
  fireEvent.click(view.getByRole('button', { name: /Parcelamento/ }));
  fireEvent.click(view.getByRole('option', { name: /^6x/ }));

  assert.match(
    view.getByRole('button', { name: /Confirmar e pagar/ }).textContent!,
    /6x de até R\$\s*[\d.,]+/,
  );
  const payButton = view.getByRole('button', { name: /Confirmar e pagar/ });
  assert.equal(payButton.querySelectorAll('span > span').length, 2);
  assert.equal(payButton.querySelector('span > span')?.textContent, 'Confirmar e pagar');
  const totalAmount = view.getByText('Total da compra').nextElementSibling?.textContent;
  assert.ok(totalAmount);
  assert.ok(!payButton.textContent?.includes(totalAmount));
  assert.match(view.getByLabelText('Resumo da compra').textContent!, /6x de até R\$/);
});

test('one submit prepares the reservation then tokenizes and pays without leaving the page or duplicating submission', async () => {
  const calls: string[] = [];
  let options: CieloSopOptions | undefined;
  checkoutApi.createCheckout = async () => {
    calls.push('reservation');
    return {
      success: true,
      order,
      payment,
      idempotentReplay: false,
      resume: {
        reference,
        token: 'T'.repeat(64),
        path: `/checkout/${reference}`,
        expiresAt: order.expiresAt!,
      },
    };
  };
  checkoutApi.getCieloSopAccessToken = async () => {
    calls.push('access-token');
    return { environment: 'sandbox', accessToken: 'sandbox-fixture' };
  };
  window.bpSop_silentOrderPost = (value) => {
    calls.push('tokenize');
    options = value;
  };
  checkoutApi.createCheckoutPayment = async (...args) => {
    calls.push('payment');
    assert.equal(JSON.stringify(args).includes('4111111111111111'), false);
    assert.equal(args[0], reference);
    return {
      kind: 'response',
      success: true,
      code: 'payment_created',
      message: 'Pagamento registrado.',
      replayed: false,
      payment: null,
    };
  };
  checkoutApi.resumeCheckout = async () => ({
    kind: 'ready',
    data: {
      success: true,
      order: {
        ...order,
        status: 'confirmado',
        reservationConfirmed: true,
        paymentStatus: 'approved',
      },
      confirmation: { reservationCode: 'SIMULATED-1', confirmedAt: null },
      payment,
    },
  });
  const view = setup();
  await fill(view);
  assert.deepEqual(calls, []);
  fireEvent.submit(view.container.querySelector('form')!);
  fireEvent.submit(view.container.querySelector('form')!);
  await waitFor(() => assert.deepEqual(calls, ['reservation', 'access-token', 'tokenize']));
  assert.equal(
    view.getByRole('heading', { name: 'Confirme e pague' }).textContent,
    'Confirme e pague',
  );
  assert.equal(window.location.pathname, `/checkout/${reference}`);
  assert.equal(window.location.href.includes('T'.repeat(64)), false);
  options!.onSuccess({ PaymentToken: '11111111-1111-4111-8111-111111111111' });
  await waitFor(() => assert.ok(view.getByText('Reserva confirmada!')));
  assert.deepEqual(calls, ['reservation', 'access-token', 'tokenize', 'payment']);
  assert.ok(view.getByText('SIMULATED-1'));
});

test('a rejected new-reservation card payment navigates to the tracking page and offers safe retry', async () => {
  const token = 'W'.repeat(64);
  let submissions = 0;
  checkoutApi.createCheckout = async () => {
    saveCheckoutResumeToken(reference, token, order.expiresAt!);
    return { success: true, order, payment, idempotentReplay: false, resume: { reference, token, path: `/checkout/${reference}`, expiresAt: order.expiresAt! } };
  };
  checkoutApi.getCieloSopAccessToken = async () => ({ environment: 'sandbox', accessToken: 'sandbox-fixture' });
  window.bpSop_silentOrderPost = (options) => options.onSuccess({ PaymentToken: '11111111-1111-4111-8111-111111111111' });
  checkoutApi.createCheckoutPayment = async () => {
    submissions++;
    return { kind: 'response', success: true, code: 'rejected', message: 'Não aprovado', replayed: false, payment: null };
  };
  checkoutApi.resumeCheckout = async () => ({
    kind: 'ready', data: {
      success: true,
      order: { ...order, origin: 'website', status: 'pagamento_recusado', paymentStatus: 'rejected' },
      confirmation: null,
      payment: { ...payment, methods: ['pix', 'card'], attempt: { status: 'rejected', method: 'card', amount: '3192.24', currency: 'BRL', expiresAt: null, paidAt: null, pix: null } },
    },
  });
  const view = setup(false, payment, true);
  await fill(view);
  fireEvent.submit(view.container.querySelector('form')!);
  await waitFor(() => assert.ok(view.getByRole('heading', { name: 'Pagamento não aprovado' })));
  assert.equal(window.location.pathname, `/checkout/${reference}/pagamento-recusado`);
  assert.equal(window.location.href.includes(token), false);
  assert.ok(view.getByRole('button', { name: 'Tentar novamente com Pix' }));
  assert.equal(submissions, 1);
});

test('reports Pix status lookup failure and allows a safe manual retry without another payment', async () => {
  const calls: string[] = [];
  const pixAttempt = {
    status: 'pending' as const,
    method: 'pix' as const,
    amount: '3001.00',
    baseAmount: '3001.00',
    processingFeeAmount: '0.00',
    processingFeeRate: '0.00',
    currency: 'BRL' as const,
    expiresAt: order.expiresAt,
    paidAt: null,
    pix: {
      copyPaste: '00020101021226890014br.gov.bcb.pix',
      qrCodeBase64:
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
    },
  };
  const pixPayment = {
    ...payment,
    methods: ['card', 'pix'] as Array<'card' | 'pix'>,
  };
  checkoutApi.createCheckout = async () => {
    calls.push('reservation');
    return {
      success: true,
      order,
      payment: pixPayment,
      idempotentReplay: false,
      resume: {
        reference,
        token: 'T'.repeat(64),
        path: `/checkout/${reference}`,
        expiresAt: order.expiresAt!,
      },
    };
  };
  checkoutApi.getCieloSopAccessToken = async () => {
    calls.push('unexpected-tokenization');
    return null;
  };
  checkoutApi.createCheckoutPayment = async (_reference, _credentials, amount, payload) => {
    calls.push('pix');
    assert.equal(amount, '3001.00');
    assert.deepEqual(
      { paymentMethod: payload.paymentMethod, paymentMethodId: payload.paymentMethodId },
      { paymentMethod: 'pix', paymentMethodId: 'pix' },
    );
    return {
      kind: 'response',
      success: true,
      code: 'payment_pending',
      message: 'Pix gerado.',
      replayed: false,
      payment: pixAttempt,
    };
  };
  let resumeCalls = 0;
  checkoutApi.resumeCheckout = async () => {
    resumeCalls += 1;
    if (resumeCalls === 1) return { kind: 'unavailable' };
    return {
      kind: 'ready',
      data: {
        success: true,
        order: { ...order, status: 'pagamento_pendente', paymentStatus: 'pending' },
        confirmation: null,
        payment: {
          ...pixPayment,
          attempt: pixAttempt,
        },
      },
    };
  };

  const view = setup(false, pixPayment);
  await waitFor(() =>
    assert.equal(
      view.getByRole('button', { name: 'Pix, aprovação rápida' }).hasAttribute('disabled'),
      false,
    ),
  );
  fireEvent.click(view.getByRole('button', { name: 'Pix, aprovação rápida' }));
  fireEvent.change(view.getByLabelText(/CPF do responsável pela reserva/), { target: { value: '12345678909' } });
  fireEvent.change(view.getByLabelText(/CPF ou CNPJ de quem vai pagar o Pix/), {
    target: { value: '12345678901' },
  });
  fireEvent.click(view.getByRole('checkbox', { name: /Li e aceito/ }));
  fireEvent.submit(view.container.querySelector('form')!);

  await waitFor(() => assert.ok(view.getByText('Pix gerado · aguardando pagamento')));
  assert.ok(view.getByLabelText('Código Pix copia e cola'));
  await waitFor(() =>
    assert.ok(view.getByRole('heading', { name: 'Não foi possível atualizar o Pix' })),
  );
  assert.ok(view.getByText(/consulta automática foi interrompida/i));
  assert.ok(view.getByText(/última resposta informava pagamento pendente/i));
  assert.ok(view.getByText(/antes de iniciar outro pagamento/i));
  fireEvent.click(view.getByRole('button', { name: 'Atualizar situação' }));
  await waitFor(() => assert.equal(resumeCalls, 2));
  assert.deepEqual(calls, ['reservation', 'pix']);
  assert.equal(window.location.pathname, `/checkout/${reference}`);
  assert.ok(view.getByLabelText('Código Pix copia e cola'));
  assert.ok(view.getByText(/só será confirmada após a verificação do pagamento/i));
});

test('Pix requires payer identity before reserving and an uncertain gateway result opens order review once', async () => {
  const pixPayment = { ...payment, methods: ['card', 'pix'] as Array<'card' | 'pix'> };
  let orders = 0;
  checkoutApi.createCheckout = async () => {
    orders += 1;
    return {
      success: true,
      order,
      payment: pixPayment,
      idempotentReplay: false,
      resume: {
        reference,
        token: 'T'.repeat(64),
        path: `/checkout/${reference}`,
        expiresAt: order.expiresAt!,
      },
    };
  };
  checkoutApi.createCheckoutPayment = async (_ref, _credentials, _amount, payload) => {
    assert.deepEqual(payload.payerIdentification, { type: 'CPF', number: '12345678901' });
    return {
      kind: 'response',
      success: false,
      code: 'gateway_result_unknown',
      message: 'Resultado em conferência.',
      replayed: false,
      payment: null,
    };
  };
  checkoutApi.resumeCheckout = async () => ({ kind: 'unavailable' });
  const view = setup(false, pixPayment);
  await waitFor(() =>
    assert.equal(
      view.getByRole('button', { name: 'Pix, aprovação rápida' }).hasAttribute('disabled'),
      false,
    ),
  );
  fireEvent.click(view.getByRole('button', { name: 'Pix, aprovação rápida' }));
  fireEvent.change(view.getByLabelText(/CPF do responsável pela reserva/), { target: { value: '12345678909' } });
  fireEvent.click(view.getByRole('checkbox', { name: /Li e aceito/ }));
  fireEvent.submit(view.container.querySelector('form')!);
  assert.equal(
    (
      view.getByLabelText(/CPF ou CNPJ de quem vai pagar o Pix/) as HTMLInputElement
    ).checkValidity(),
    false,
  );
  assert.equal(orders, 0);
  fireEvent.click(view.getByRole('checkbox', { name: 'Usar o mesmo CPF do titular' }));
  assert.equal((view.getByLabelText(/CPF ou CNPJ de quem vai pagar o Pix/) as HTMLInputElement).value, '123.456.789-09');
  assert.equal(orders, 0);
  fireEvent.change(view.getByLabelText(/CPF ou CNPJ de quem vai pagar o Pix/), {
    target: { value: '12345678901' },
  });
  fireEvent.submit(view.container.querySelector('form')!);
  await waitFor(() => assert.ok(view.getByRole('heading', { name: 'Pagamento em conferência' })));
  assert.equal(orders, 1);
  assert.equal(view.queryByRole('button', { name: 'Gerar Pix para pagar aqui' }), null);
  assert.equal(view.getAllByRole('link', { name: /Falar no WhatsApp/ }).length, 1);
  assert.equal(
    new URL(
      view.getByRole('link', { name: /Falar no WhatsApp/ }).getAttribute('href')!,
    ).searchParams
      .get('text')!
      .includes('12345678901'),
    false,
  );
  assert.equal(view.queryByText(/Não foi possível liberar o pagamento para esta acomodação/), null);
  assert.equal(view.queryByLabelText('Código Pix copia e cola'), null);
});

test('a Stays reservation requiring review never presents tracking as a generated Pix', async () => {
  const pixPayment = { ...payment, methods: ['card', 'pix'] as Array<'card' | 'pix'> };
  let paymentCalls = 0;
  checkoutApi.createCheckout = async () => ({
    success: false,
    code: 'stays_reservation_not_reserved',
    message: 'A reserva da Stays exige conferência. Nenhum pagamento foi iniciado.',
    order: { ...order, status: 'atencao_operacional' },
    payment: pixPayment,
    idempotentReplay: false,
    resume: {
      reference,
      token: 'T'.repeat(64),
      path: `/checkout/${reference}`,
      expiresAt: order.expiresAt!,
    },
  });
  checkoutApi.createCheckoutPayment = async () => {
    paymentCalls += 1;
    return { kind: 'unavailable' };
  };
  checkoutApi.resumeCheckout = async () => ({ kind: 'unavailable' });

  const view = setup(false, pixPayment);
  await waitFor(() =>
    assert.equal(
      view.getByRole('button', { name: 'Pix, aprovação rápida' }).hasAttribute('disabled'),
      false,
    ),
  );
  fireEvent.click(view.getByRole('button', { name: 'Pix, aprovação rápida' }));
  fireEvent.change(view.getByLabelText(/CPF do responsável pela reserva/), { target: { value: '12345678909' } });
  fireEvent.change(view.getByLabelText(/CPF ou CNPJ de quem vai pagar o Pix/), {
    target: { value: '12345678901' },
  });
  fireEvent.click(view.getByRole('checkbox', { name: /Li e aceito/ }));
  fireEvent.submit(view.container.querySelector('form')!);

  await waitFor(() => assert.ok(view.getByRole('heading', { name: 'Pagamento não iniciado' })));
  assert.ok(view.getByText(/A reserva da Stays exige conferência/));
  const support = new URL(
    view.getByRole('link', { name: /Falar no WhatsApp/ }).getAttribute('href')!,
  );
  const message = support.searchParams.get('text')!;
  assert.ok(message.includes('Como quero pagar: Pix'));
  assert.ok(message.includes(bookingData.property.id));
  assert.ok(message.includes(reference));
  assert.equal(message.includes('Sandbox Guest'), false);
  assert.equal(message.includes('guest@example.test'), false);
  assert.equal(view.queryByLabelText('Código Pix copia e cola'), null);
  assert.equal(paymentCalls, 0);
});

test('a changed quote requires fresh consent and never starts Cielo', async () => {
  let tokens = 0;
  checkoutApi.createCheckout = async () => ({
    success: false,
    code: 'quote_changed',
    payment,
    idempotentReplay: false,
  });
  checkoutApi.getCieloSopAccessToken = async () => {
    tokens++;
    return null;
  };
  crcnBackendApi.calculatePrice = async () => ({ ...bookingData.quote, total: 3200 });
  const view = setup();
  await fill(view);
  fireEvent.submit(view.container.querySelector('form')!);
  await waitFor(() =>
    assert.match(view.getByRole('alert').textContent!, /preço ou a disponibilidade mudou/),
  );
  assert.equal(
    (view.getByRole('checkbox', { name: /Li e aceito/ }) as HTMLInputElement).checked,
    false,
  );
  assert.equal(tokens, 0);
  assert.equal(window.location.pathname, '/');
  assert.match(view.getByRole('button', { name: /Confirmar e pagar/ }).textContent!, /3.403,90/);
});

test('a recovered paid order is displayed without tokenization or another payment', async () => {
  let tokens = 0;
  checkoutApi.createCheckout = async () => ({
    success: true,
    order: { ...order, status: 'pago_em_confirmacao', paymentStatus: 'approved' },
    payment,
    idempotentReplay: true,
    resume: {
      reference,
      token: 'T'.repeat(64),
      path: `/checkout/${reference}`,
      expiresAt: order.expiresAt!,
    },
  });
  checkoutApi.getCieloSopAccessToken = async () => {
    tokens++;
    return null;
  };
  checkoutApi.resumeCheckout = async () => ({
    kind: 'ready',
    data: {
      success: true,
      order: { ...order, status: 'pagamento_recusado', paymentStatus: 'rejected' },
      confirmation: null,
      payment,
    },
  });
  const view = setup();
  await fill(view);
  fireEvent.submit(view.container.querySelector('form')!);
  await waitFor(() => assert.ok(view.getByText('Pagamento não aprovado')));
  assert.equal(tokens, 0);
  assert.equal(view.queryByRole('button', { name: /Confirmar e pagar/ }), null);
  fireEvent.click(view.getByRole('button', { name: 'Atualizar situação' }));
  assert.equal(tokens, 0);
});

test('park tickets stay absent even if an old preview flag is returned', async () => {
  const view = setup(true);
  await fill(view);
  assert.equal(view.queryByRole('checkbox', { name: /Sim, quero adicionar ingressos/ }), null);
  assert.equal(
    view.getByRole('button', { name: /Confirmar e pagar/ }).hasAttribute('disabled'),
    false,
  );
});

for (const enabled of [false, undefined, true]) {
  test(`checkout entry keeps our checkout when payment UI readiness is ${String(enabled)}`, async () => {
    let orders = 0;
    checkoutApi.createCheckout = async () => {
      orders++;
      return null;
    };
    checkoutApi.getCheckoutReadiness = async () => ({
      kind: 'ready',
      data: {
        success: true,
        ready: true,
        checkoutEnabled: true,
        termsAvailable: true,
        singlePageCheckoutEnabled: enabled,
        parkTicketsPreviewEnabled: false,
        payment,
      },
    });
    checkoutApi.getCheckoutTerms = async () => ({
      kind: 'ready',
      data: {
        success: true,
        terms: { version: 'v1', snapshot: { Cancelamento: 'Condições de teste.' } },
      },
    });
    crcnBackendApi.getStaysCheckoutReadiness = async () => ({
      ready: true,
      code: null,
      message: 'Checkout Stays disponível.',
    });
    const view = render(
      React.createElement(CheckoutEntry, {
        isOpen: true,
        bookingData,
        currency: 'BRL',
        guestPrefill: {
          fullName: 'Sandbox Guest',
          email: 'guest@example.test',
          phone: '11999999999',
        },
        onClose() {},
      }),
    );
    await waitFor(
      () =>
        assert.ok(
          view.getByRole('heading', {
            name: 'Confirme e pague',
          }),
        ),
      { timeout: 10000 },
    );
    assert.equal(view.queryByRole('checkbox', { name: /Sim, quero adicionar ingressos/ }), null);
    assert.equal(orders, 0);
  });
}

test('readiness failure keeps our checkout open without creating an order or redirecting', async () => {
  let orders = 0;
  checkoutApi.createCheckout = async () => {
    orders += 1;
    throw new Error('Unexpected order');
  };
  checkoutApi.getCheckoutTerms = async () => ({ kind: 'unavailable' });
  checkoutApi.getCheckoutReadiness = async () => {
    throw new Error('Network unavailable');
  };
  crcnBackendApi.getStaysCheckoutReadiness = async () => ({
    ready: true,
    code: null,
    message: 'Checkout Stays disponível.',
  });
  const view = render(
    React.createElement(CheckoutEntry, {
      isOpen: true,
      bookingData,
      currency: 'BRL',
      guestPrefill: { fullName: '', email: '', phone: '' },
      onClose() {},
    }),
  );
  await waitFor(() => assert.ok(view.getByRole('heading', { name: 'Confirme e pague' })), {
    timeout: 10000,
  });
  assert.equal(view.queryByRole('button', { name: 'Continuar na Stays' }), null);
  assert.equal(orders, 0);
});

test('a slow readiness response keeps our checkout and enables payment only after readiness', async () => {
  let showSupport: (() => void) | undefined;
  window.setTimeout = ((callback: () => void, delay?: number) => {
    if (delay === 10_000) {
      showSupport = callback;
      return 12345;
    }
    return originalWindowTimeout(callback, delay);
  }) as typeof window.setTimeout;
  checkoutApi.getCheckoutTerms = async () => ({
    kind: 'ready',
    data: {
      success: true,
      terms: { version: 'v1', snapshot: { Cancelamento: 'Condições de teste.' } },
    },
  });
  let finish:
    ((value: Awaited<ReturnType<typeof checkoutApi.getCheckoutReadiness>>) => void) | undefined;
  checkoutApi.getCheckoutReadiness = () =>
    new Promise((resolve) => {
      finish = resolve;
    });
  crcnBackendApi.getStaysCheckoutReadiness = async () => ({
    ready: true,
    code: null,
    message: 'Checkout Stays disponível.',
  });
  const view = render(
    React.createElement(CheckoutEntry, {
      isOpen: true,
      bookingData,
      currency: 'BRL',
      guestPrefill: { fullName: '', email: '', phone: '' },
      onClose() {},
    }),
  );
  await waitFor(() => assert.ok(view.getByRole('heading', { name: 'Confirme e pague' })));
  assert.equal(view.queryByRole('button', { name: 'Continuar na Stays' }), null);
  const { act } = await import('@testing-library/react');
  await act(async () => showSupport!());
  assert.ok(view.getByRole('link', { name: /Falar no WhatsApp/ }));
  await act(async () => {
    finish!({
      kind: 'ready',
      data: {
        success: true,
        ready: true,
        checkoutEnabled: true,
        termsAvailable: true,
        singlePageCheckoutEnabled: true,
        payment,
      },
    });
  });
  assert.ok(view.getByRole('heading', { name: 'Confirme e pague' }));
  assert.equal(view.queryByRole('button', { name: 'Continuar na Stays' }), null);
  assert.equal(view.queryByRole('link', { name: /Falar no WhatsApp/ }), null);
});

test('creates the Mercado Pago Pix only after the new reservation is prepared', async () => {
  const calls: string[] = [];
  const pixPayment = { enabled: true, methods: ['pix'] as Array<'pix'>, publicKey: null, provider: 'mercadopago_qr_orders' as const };
  checkoutApi.createCheckout = async () => {
    calls.push('reservation');
    return { success: true, order, payment: pixPayment, idempotentReplay: false, resume: { reference, token: 'T'.repeat(64), path: `/checkout/${reference}`, expiresAt: order.expiresAt! } };
  };
  checkoutApi.createCheckoutPayment = async () => {
    calls.push('pix');
    return { kind: 'response', success: true, code: 'pending', message: 'Pix gerado', replayed: false, payment: { status: 'pending', method: 'pix', amount: '3001.00', currency: 'BRL', expiresAt: order.expiresAt, paidAt: null, pix: { copyPaste: 'pix-copia-cola-teste', qrCodeBase64: null } } };
  };
  checkoutApi.resumeCheckout = async () => ({ kind: 'unavailable' });
  const view = setup(false, pixPayment);
  await waitFor(() => assert.equal(view.getByRole('checkbox', { name: /Li e aceito/ }).hasAttribute('disabled'), false));
  fireEvent.change(view.getByLabelText(/CPF do responsável pela reserva/), { target: { value: '12345678909' } });
  fireEvent.change(view.getByLabelText(/CPF ou CNPJ de quem vai pagar o Pix/), { target: { value: '12345678901' } });
  fireEvent.click(view.getByRole('checkbox', { name: /Li e aceito/ }));
  fireEvent.submit(view.container.querySelector('form')!);
  await waitFor(() => assert.ok(view.getByLabelText('Código Pix copia e cola')));
  assert.deepEqual(calls, ['reservation', 'pix']);
  assert.equal((view.getByLabelText('Código Pix copia e cola') as HTMLTextAreaElement).value, 'pix-copia-cola-teste');
});

test('shows Pix first and preselected while keeping Cielo card optional', async () => {
  const bothMethods = { enabled: true, methods: ['card', 'pix'] as Array<'card' | 'pix'>, publicKey: null, provider: 'cielo_sandbox' as const };
  const view = setup(false, bothMethods);
  const pixOption = view.getByRole('button', { name: 'Pix, aprovação rápida' });
  const cardOption = view.getByRole('button', { name: /Cartão, processado pela Cielo/ });

  assert.ok(pixOption.compareDocumentPosition(cardOption) & Node.DOCUMENT_POSITION_FOLLOWING);
  await waitFor(() => assert.equal(pixOption.getAttribute('aria-pressed'), 'true'));
  assert.equal(cardOption.getAttribute('aria-pressed'), 'false');
  await waitFor(() => assert.equal(cardOption.hasAttribute('disabled'), false));
  fireEvent.click(cardOption);
  await waitFor(() => assert.equal(cardOption.getAttribute('aria-pressed'), 'true'));
  assert.equal(pixOption.getAttribute('aria-pressed'), 'false');
});

test('shows an unavailable dates message and does not create a Pix', async () => {
  let payments = 0;
  const pixPayment = { enabled: true, methods: ['pix'] as Array<'pix'>, publicKey: null, provider: 'mercadopago_qr_orders' as const };
  checkoutApi.createCheckout = async () => ({ success: false, code: 'dates_unavailable', message: 'Este imóvel não está disponível para as datas selecionadas.', payment: pixPayment, idempotentReplay: false });
  checkoutApi.createCheckoutPayment = async () => { payments++; return { kind: 'unavailable' }; };
  const view = setup(false, pixPayment);
  await waitFor(() => assert.equal(view.getByRole('checkbox', { name: /Li e aceito/ }).hasAttribute('disabled'), false));
  fireEvent.change(view.getByLabelText(/CPF do responsável pela reserva/), { target: { value: '12345678909' } });
  fireEvent.change(view.getByLabelText(/CPF ou CNPJ de quem vai pagar o Pix/), { target: { value: '12345678901' } });
  fireEvent.click(view.getByRole('checkbox', { name: /Li e aceito/ }));
  fireEvent.submit(view.container.querySelector('form')!);
  await waitFor(() => assert.ok(view.getByText('Este imóvel não está disponível para as datas selecionadas.')));
  assert.equal(payments, 0);
});

test('preview recalculates six installments for the stay plus selected Lagoa tickets', async (t) => {
  t.mock.timers.enable({ apis: ['Date'], now: new Date('2026-12-18T15:00:00Z') });
  const { CieloCheckoutPreviewPage } = await import('../src/components/booking/CieloCheckoutPreviewPage.tsx');
  const { getCieloCardPricing, formatCieloCardPayment } = await import('../src/components/booking/CieloSopCardForm.tsx');
  const view = render(React.createElement(CieloCheckoutPreviewPage));
  fireEvent.click(view.getByRole('button', { name: /Cartão, processado pela Cielo/ }));
  fireEvent.click(view.getByRole('button', { name: /Parcelamento/ }));
  fireEvent.click(view.getByRole('option', { name: /^6x/ }));
  fireEvent.click(view.getByRole('button', { name: /Lagoa Termas Parque/ }));
  fireEvent.click(view.getByRole('button', { name: /19\/12/ }));
  const summary = view.getByLabelText('Resumo do pagamento');
  const check = (amount: number) => {
    const pricing = getCieloCardPricing(amount.toFixed(2), 6);
    assert.ok(summary.textContent?.includes(formatCieloCardPayment(pricing)));
    assert.ok(summary.textContent?.includes((pricing.totalCents / 100).toLocaleString('pt-BR', { minimumFractionDigits: 2 })));
  };
  assert.match(summary.textContent!, /2 × Lagoa.*180,00/);
  check(1080);
  fireEvent.click(view.getByRole('button', { name: 'Diminuir ingressos' }));
  check(990);
  fireEvent.click(view.getByRole('button', { name: 'Remover ingressos' }));
  check(900);
});

test('Lagoa removes an expired selection at 14h and keeps tomorrow available', async t => {
  t.mock.timers.enable({ apis: ['Date'], now: new Date('2026-12-18T16:59:59Z') });
  const { CieloCheckoutPreviewPage } = await import('../src/components/booking/CieloCheckoutPreviewPage.tsx');
  const view = render(React.createElement(CieloCheckoutPreviewPage));
  fireEvent.click(view.getByRole('button', { name: /Lagoa Termas Parque/ }));
  const today = view.getByRole('button', { name: /18\/12/ });
  fireEvent.click(today);
  const summary = view.getByLabelText('Resumo do pagamento');
  assert.match(summary.textContent!, /180,00/);
  assert.ok(view.getByText(/Ingresso não reembolsável/));
  t.mock.timers.tick(1000);
  fireEvent.focus(window);
  assert.ok(today.hasAttribute('disabled'));
  assert.doesNotMatch(summary.textContent!, /Lagoa/);
  assert.equal(view.getByRole('button', { name: /19\/12/ }).hasAttribute('disabled'), false);
});

test('new reservations offer Lagoa with confirmed sale availability', async (t) => {
  t.mock.timers.enable({ apis: ['Date'], now: new Date('2026-11-09T15:00:00Z') });
  const view = setup(false, { ...payment, provider: 'cielo', methods: ['pix', 'card'] }, false, true);
  fireEvent.click(await view.findByRole('button', { name: /Lagoa Termas Parque/ }));
  fireEvent.click(view.getByRole('button', { name: /11\/11/ }));
  const summary = view.getByLabelText('Resumo do pagamento');
  assert.match(summary.textContent!, /2 × Lagoa.*180,00/);
  assert.match(summary.textContent!, /3\.181,00/);
  assert.ok(view.getByText(/nossa equipe acompanha a emissão/));
});
