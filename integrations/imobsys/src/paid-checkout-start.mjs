import { cardPricing } from './checkout-quote.mjs';

/** Creates and verifies a supplier hold before starting a sandbox payment. */
export function createPaidCheckoutStart({ quoteProvider, contextStore, operations, reservations, verifyReservation, cielo, enabled = false, reservationVerificationReady = false }) {
  return {
    async start(input) {
      if (!enabled) throw new Error('Integração desativada.');
      if (reservationVerificationReady !== true || typeof reservations?.create !== 'function' || typeof verifyReservation !== 'function') throw new Error('A verificação do bloqueio ImobSys ainda não está habilitada.');
      if (!input || !/^[A-Za-z0-9]{1,25}$/.test(input.id || '') || !['pix', 'card'].includes(input.method)) throw new Error('Pedido inválido.');
      const customer = input.customer;
      if (!customer || typeof customer.name !== 'string' || !customer.name.trim() || typeof customer.email !== 'string' || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(customer.email.trim()) || customer.email.trim().length > 254 || !/^\d{11}$/.test(customer.cpf || '') || !/^\d{10,13}$/.test(customer.phone || '')) throw new Error('Dados do hóspede inválidos.');
      const candidate = { id: input.id, propertyId: input.propertyId, from: input.from, to: input.to, guests: input.guests, reservationInput: { customer: { name: customer.name, email: customer.email.trim().toLowerCase(), cpf: customer.cpf, phone: customer.phone } } };
      const quote = await quoteProvider(candidate);
      if (quote.provider !== 'imobsys-crcn' || quote.propertyId !== input.propertyId || quote.from !== input.from || quote.to !== input.to || quote.guests !== input.guests || !Number.isSafeInteger(quote.pix?.totalCents) || quote.pix.totalCents !== input.acceptedBaseCents) throw new Error('Cotação divergente.');
      const property = /^imobsys-crcn-([1-9]\d*)-([1-9]\d*)$/.exec(input.propertyId || '');
      const fields = candidate.reservationInput?.fields;
      if (!property || candidate.reservationInput?.sourcePropertyId !== input.propertyId || fields?.idImovel !== property[2] || fields.entrada !== input.from || fields.saida !== input.to || typeof fields.totalDinheiro !== 'string' || !/^\d+(?:\.\d{1,2})?$/.test(fields.totalDinheiro) || Math.round(Number(fields.totalDinheiro) * 100) !== quote.pix.totalCents) throw new Error('Dados da pré-reserva divergentes.');
      const amountCents = input.method === 'pix' ? quote.pix.totalCents : cardPricing(quote.pix.totalCents, input.installments).totalCents;
      const order = { id: input.id, merchantOrderId: input.id, simulation: true, propertyId: quote.propertyId, from: quote.from, to: quote.to, guests: quote.guests, amountCents, method: input.method, ...(input.method === 'card' ? { installments: input.installments } : {}) };
      operations.claim(input.id, { order }, 'reservation_starting');
      try {
        const storedQuote = { provider: quote.provider, propertyId: quote.propertyId, from: quote.from, to: quote.to, guests: quote.guests, pix: { totalCents: quote.pix.totalCents }, supplierPayableObservedCents: Number.isSafeInteger(quote.supplierPayableObservedCents) && quote.supplierPayableObservedCents > 0 ? quote.supplierPayableObservedCents : null };
        contextStore.save(input.id, { quote: storedQuote, reservationInput: candidate.reservationInput });
        const reservation = await reservations.create(candidate.reservationInput);
        operations.advance(input.id, 'reservation_returned', { reference: reservation.reference });
        const evidence = await verifyReservation(reservation, quote, input);
        if (!evidence || evidence.verified !== true || evidence.reference !== reservation.reference || evidence.propertyId !== input.propertyId || evidence.from !== input.from || evidence.to !== input.to || evidence.guests !== input.guests || evidence.amountCents !== quote.pix.totalCents || evidence.inventoryBlocked !== true) throw new Error('A ImobSys não confirmou o bloqueio do imóvel e das datas.');
        contextStore.update(input.id, { quote: storedQuote, reservationInput: candidate.reservationInput, reservation: evidence });
        operations.advance(input.id, 'reservation_verified', { reference: reservation.reference, inventoryBlocked: true });
        operations.advance(input.id, 'payment_starting', {});
        const common = { merchantOrderId: input.id, amountCents, customerName: customer.name, customerIdentity: customer.cpf };
        const result = input.method === 'pix' ? await cielo.createPix(common) : await cielo.createCard({ ...common, paymentToken: input.paymentToken, installments: input.installments });
        const paymentId = result?.Payment?.PaymentId;
        if (typeof paymentId !== 'string' || !paymentId) throw new Error('Pagamento requer conferência.');
        operations.advance(input.id, 'payment_pending', { order, paymentId });
        return { orderId: input.id, reservationReference: reservation.reference, paymentId, status: 'payment_pending', simulation: true, qrCode: input.method === 'pix' ? result.Payment.QrCodeString || null : null };
      } catch (error) {
        operations.advance(input.id, 'attention_required', { reason: 'pre_reservation_or_payment_requires_review' });
        throw error;
      }
    },
  };
}
