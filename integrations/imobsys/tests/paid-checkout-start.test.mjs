import test from 'node:test';
import assert from 'node:assert/strict';
import { randomBytes } from 'node:crypto';
import { openCheckoutOperationStore } from '../src/checkout-operation-store.mjs';
import { openCheckoutContextStore } from '../src/checkout-context-store.mjs';
import { createPaidCheckoutStart } from '../src/paid-checkout-start.mjs';

for (const method of ['pix', 'card']) test(`${method}: persiste o contexto antes de iniciar o pagamento`, async () => {
  const operations = openCheckoutOperationStore(':memory:');
  const contextStore = openCheckoutContextStore(':memory:', randomBytes(32));
  const input = { id: 'ORDER1', propertyId: 'imobsys-crcn-2-663', from: '2027-05-17', to: '2027-05-19', guests: 2, acceptedBaseCents: 52300, method, installments: 6, paymentToken: 'TESTTOKEN', customer: { name: 'Teste', email: 'Pessoa@Example.com', cpf: '12345678901', phone: '64999999999' } };
  let reservationCalls = 0, paymentCalls = 0;
  const flow = createPaidCheckoutStart({ enabled: true, reservationVerificationReady: true, operations, contextStore, reservations: { create: async () => { reservationCalls++; return { reference: '1605' }; } }, verifyReservation: async reservation => ({ verified: true, reference: reservation.reference, propertyId: input.propertyId, from: input.from, to: input.to, guests: input.guests, amountCents: 52300, inventoryBlocked: true }), quoteProvider: async candidate => { assert.equal('paymentToken' in candidate, false); candidate.reservationInput = { ...candidate.reservationInput, sourcePropertyId: input.propertyId, fields: { idImovel: '663', entrada: input.from, saida: input.to, totalDinheiro: '523.00' } }; return { ...input, provider: 'imobsys-crcn', pix: { totalCents: 52300 } }; }, cielo: { createPix: charge, createCard: charge } });
  async function charge() { paymentCalls++; assert.equal(contextStore.load(input.id).reservationInput.customer.name, 'Teste'); assert.equal(contextStore.load(input.id).reservationInput.customer.email, 'pessoa@example.com'); assert.equal(contextStore.load(input.id).reservation.reference, '1605'); return { Payment: { PaymentId: 'PAY1', QrCodeString: 'TEST' } }; }
  try {
    const started = await flow.start(input);
    assert.equal(started.status, 'payment_pending');
    assert.equal(started.reservationReference, '1605');
    assert.equal(operations.get(input.id).payload.paymentId, 'PAY1');
    await assert.rejects(flow.start(input));
    assert.equal(reservationCalls, 1);
    assert.equal(paymentCalls, 1);
    assert.equal(JSON.stringify(contextStore.load(input.id)).includes('TESTTOKEN'), false);
  } finally { operations.close(); contextStore.close(); }
});

test('não chama a Cielo quando a ImobSys não comprova o bloqueio', async () => {
  const operations = openCheckoutOperationStore(':memory:');
  const contextStore = openCheckoutContextStore(':memory:', randomBytes(32));
  const input = { id: 'ORDER2', propertyId: 'imobsys-crcn-2-663', from: '2027-06-14', to: '2027-06-16', guests: 2, acceptedBaseCents: 52300, method: 'pix', customer: { name: 'Teste', email: 'pessoa@example.com', cpf: '12345678901', phone: '64999999999' } };
  let paymentCalls = 0;
  const flow = createPaidCheckoutStart({ enabled: true, reservationVerificationReady: true, operations, contextStore, reservations: { create: async () => ({ reference: '1606' }) }, verifyReservation: async () => ({ verified: false }), quoteProvider: async candidate => { candidate.reservationInput = { sourcePropertyId: input.propertyId, customer: input.customer, fields: { idImovel: '663', entrada: input.from, saida: input.to, totalDinheiro: '523.00' } }; return { provider: 'imobsys-crcn', propertyId: input.propertyId, from: input.from, to: input.to, guests: 2, pix: { totalCents: 52300 } }; }, cielo: { createPix: async () => { paymentCalls++; } } });
  try {
    await assert.rejects(flow.start(input), /não confirmou o bloqueio/);
    assert.equal(paymentCalls, 0);
    assert.equal(operations.get(input.id).state, 'attention_required');
  } finally { operations.close(); contextStore.close(); }
});
