import test from 'node:test';
import assert from 'node:assert/strict';
import { openCheckoutOperationStore } from '../src/checkout-operation-store.mjs';
import { createPaidReservationOrchestrator } from '../src/paid-reservation-orchestrator.mjs';
import { cardPricing } from '../src/checkout-quote.mjs';

function fixture(method = 'pix', id = 'ORDER1') {
  const operations = openCheckoutOperationStore(':memory:');
  const baseCents = 52300;
  const order = { id, merchantOrderId: id, simulation: true, propertyId: 'imobsys-crcn-2-663', from: '2027-05-17', to: '2027-05-19', guests: 2, amountCents: method === 'pix' ? baseCents : cardPricing(baseCents, 6).totalCents, installments: 6, method };
  const reservation = { verified: true, reference: '1600', propertyId: order.propertyId, from: order.from, to: order.to, guests: order.guests, amountCents: baseCents, inventoryBlocked: true };
  const quote = { ...order, pix: { totalCents: baseCents }, supplierPayableObservedCents: 41800 };
  operations.claim(id, {});
  operations.advance(id, 'payment_pending', { order, paymentId: 'PAY1' });
  return { operations, order, reservation, quote };
}

for (const method of ['pix', 'card']) test(`${method}: pagamento aprovado entra na fila usando pré-reserva já criada`, async () => {
  const { operations, order, reservation, quote } = fixture(method);
  const events = [];
  let sellerOrder;
  const flow = createPaidReservationOrchestrator({ enabled: true, operations, loadContext: async () => ({ order, paymentId: 'PAY1', quote, reservation }), cielo: { findPayment: async () => { events.push('payment'); return { MerchantOrderId: order.id, Payment: { PaymentId: 'PAY1', Status: 2, Amount: order.amountCents, Currency: 'BRL', Type: method === 'pix' ? 'Pix' : 'CreditCard', Installments: 6 } }; } }, sellerStore: { recordPaid: input => { sellerOrder = input; events.push('seller'); } } });
  try {
    assert.equal((await flow.reconcile(order.id)).status, 'awaiting_seller_confirmation');
    assert.equal((await flow.reconcile(order.id)).status, 'awaiting_seller_confirmation');
    assert.deepEqual(events, ['payment', 'seller']);
    assert.equal(sellerOrder.reservationReference, reservation.reference);
    assert.equal(sellerOrder.supplierAmountCents, 41800);
    assert.equal(sellerOrder.amountCents, order.amountCents);
  } finally { operations.close(); }
});

test('pagamento não confirmado não entra na fila do vendedor', async () => {
  const { operations, order, reservation, quote } = fixture('pix', 'ORDER2');
  let sellerCalls = 0;
  const flow = createPaidReservationOrchestrator({ enabled: true, operations, loadContext: async () => ({ order, paymentId: 'PAY1', quote, reservation }), cielo: { findPayment: async () => ({ MerchantOrderId: order.id, Payment: { PaymentId: 'PAY1', Status: 12, Amount: order.amountCents, Currency: 'BRL', Type: 'Pix' } }) }, sellerStore: { recordPaid: () => { sellerCalls++; } } });
  try { await assert.rejects(flow.reconcile(order.id)); assert.equal(sellerCalls, 0); assert.equal(operations.get(order.id).state, 'payment_pending'); } finally { operations.close(); }
});

test('pré-reserva de outro imóvel ou valor impede a conciliação', async () => {
  const { operations, order, reservation, quote } = fixture('pix', 'ORDER3');
  let paymentCalls = 0, sellerCalls = 0;
  const flow = createPaidReservationOrchestrator({ enabled: true, operations, loadContext: async () => ({ order, paymentId: 'PAY1', quote, reservation: { ...reservation, propertyId: 'imobsys-crcn-2-664' } }), cielo: { findPayment: async () => { paymentCalls++; } }, sellerStore: { recordPaid: () => { sellerCalls++; } } });
  try {
    await assert.rejects(flow.reconcile(order.id), /Pré-reserva e bloqueio não confirmados/);
    assert.equal(paymentCalls, 0);
    assert.equal(sellerCalls, 0);
    assert.equal(operations.get(order.id).state, 'payment_pending');
  } finally { operations.close(); }
});

test('falha ao gravar fila fica visível e não repete a gravação', async () => {
  const { operations, order, reservation, quote } = fixture('pix', 'ORDER4');
  let calls = 0;
  const flow = createPaidReservationOrchestrator({ enabled: true, operations, loadContext: async () => ({ order, paymentId: 'PAY1', quote, reservation }), cielo: { findPayment: async () => ({ MerchantOrderId: order.id, Payment: { PaymentId: 'PAY1', Status: 2, Amount: order.amountCents, Currency: 'BRL', Type: 'Pix' } }) }, sellerStore: { recordPaid: () => { calls++; throw new Error('storage unavailable'); } } });
  try {
    await assert.rejects(flow.reconcile(order.id));
    await assert.rejects(flow.reconcile(order.id));
    assert.equal(calls, 1);
    assert.equal(operations.get(order.id).state, 'attention_required');
    assert.deepEqual(operations.listAttention().map(item => [item.id, item.property_id, item.reason]), [['ORDER4', order.propertyId, 'paid_reservation_requires_review']]);
  } finally { operations.close(); }
});

for (const [gatewayStatus, expected] of [[3, 'payment_rejected'], [10, 'payment_cancelled'], [13, 'payment_cancelled']]) test(`estado Cielo ${gatewayStatus} não envia pedido à fila`, async () => {
  const { operations, order, reservation, quote } = fixture('pix', 'ORDER5');
  let sellerCalls = 0;
  const flow = createPaidReservationOrchestrator({ enabled: true, operations, loadContext: async () => ({ order, paymentId: 'PAY1', quote, reservation }), cielo: { findPayment: async () => ({ MerchantOrderId: order.id, Payment: { PaymentId: 'PAY1', Status: gatewayStatus, Amount: order.amountCents, Currency: 'BRL', Type: 'Pix' } }) }, sellerStore: { recordPaid: () => { sellerCalls++; } } });
  try { assert.equal((await flow.reconcile(order.id)).status, expected); assert.equal((await flow.reconcile(order.id)).status, expected); assert.equal(operations.get(order.id).state, expected); assert.equal(sellerCalls, 0); assert.deepEqual(operations.listPaymentPending(), []); } finally { operations.close(); }
});
