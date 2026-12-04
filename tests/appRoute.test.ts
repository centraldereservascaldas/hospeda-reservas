import assert from 'node:assert/strict';
import test from 'node:test';
import { getAppRoute } from '../src/utils/appRoute.ts';

const route = (pathname: string, isDevelopment = false, hostname = 'hospeda.com.br') =>
  getAppRoute(pathname, isDevelopment, hostname);

test('selects preview, partner and ImobSys routes with the existing precedence', () => {
  assert.deepEqual(route('/imobsys', true), { type: 'imobsys-preview' });
  assert.deepEqual(route('/imobsys/', true), { type: 'imobsys-preview' });
  assert.deepEqual(route('/apartamento/imobsys-crcn-1-2'), { type: 'imobsys-property' });
  assert.deepEqual(route('/checkout/imobsys'), { type: 'imobsys-checkout' });
  assert.deepEqual(route('/admin/partner-checkout'), { type: 'admin-partner-checkout' });
  assert.deepEqual(route('/checkout-preview/parceiro', true), { type: 'partner-checkout-preview' });
  assert.deepEqual(route('/checkout-preview/parceiro/operacao', true), {
    type: 'partner-operations-preview',
  });
  assert.deepEqual(route('/checkout-preview/parceiro'), { type: 'not-found' });
  assert.deepEqual(route('/checkout-preview/parceiro/operacao'), { type: 'not-found' });
});

test('allows payment and Cielo previews only in development or on local hostnames', () => {
  assert.deepEqual(route('/checkout-preview/cielo', false, 'localhost'), {
    type: 'cielo-checkout-preview',
  });
  assert.deepEqual(route('/checkout-preview/pagamento-confirmado', false, '127.0.0.1'), {
    type: 'payment-confirmation-preview',
  });
  assert.deepEqual(route('/checkout-preview/cielo', false, 'example.test'), { type: 'not-found' });
  assert.deepEqual(route('/checkout-preview/cielo', true, 'example.test'), {
    type: 'cielo-checkout-preview',
  });
  assert.deepEqual(route('/checkout-preview/cielo/', false, 'localhost'), { type: 'marketplace' });
  assert.deepEqual(route('/checkout-preview/cielo/', false, 'example.test'), { type: 'not-found' });
});

test('keeps exact-path previews distinct from normalized route checks', () => {
  assert.deepEqual(route('/imobsys/', true), { type: 'imobsys-preview' });
  assert.deepEqual(route('/admin/partner-checkout/'), { type: 'not-found' });
  assert.deepEqual(route('/checkout/imobsys/'), { type: 'marketplace' });
  assert.deepEqual(route('/contrato/'), { type: 'legal', slug: 'contrato' });
  assert.deepEqual(route('/es/search/'), { type: 'marketplace' });
  assert.deepEqual(route('/apartamento/ABC/'), { type: 'marketplace' });
  assert.deepEqual(route('/reservar/ABC/'), { type: 'marketplace' });
  assert.deepEqual(route('/checkout/ABC12/'), {
    type: 'existing-reservation-checkout',
    code: 'ABC12',
  });
});

test('recognizes checkout references only at exactly forty characters and before not found', () => {
  const reference = 'a'.repeat(40);
  assert.deepEqual(route(`/checkout/${reference}`), { type: 'checkout-resume', reference });
  assert.deepEqual(route(`/checkout/${reference}/pagamento-confirmado`), {
    type: 'checkout-resume',
    reference,
  });
  assert.deepEqual(route(`/checkout/${reference}/pagamento-recusado/`), { type: 'marketplace' });
  assert.deepEqual(route(`/checkout/${'a'.repeat(39)}`), { type: 'marketplace' });
  assert.deepEqual(route(`/checkout/${'a'.repeat(41)}`), { type: 'marketplace' });
});

test('preserves legal, auth and localized catalog routing', () => {
  assert.deepEqual(route('/privacidade'), { type: 'legal', slug: 'privacidade' });
  assert.deepEqual(route('/termos'), { type: 'legal', slug: 'termos' });
  assert.deepEqual(route('/cancelamento'), { type: 'legal', slug: 'cancelamento' });
  assert.deepEqual(route('/auth/confirm'), { type: 'auth-confirmation' });
  assert.deepEqual(route('/pt'), { type: 'marketplace' });
  assert.deepEqual(route('/search'), { type: 'marketplace' });
  assert.deepEqual(route('/en/search'), { type: 'marketplace' });
  assert.deepEqual(route('/condominios'), { type: 'marketplace' });
  assert.deepEqual(route('/s/homes'), { type: 'marketplace' });
  assert.deepEqual(route('/design-system'), { type: 'marketplace' });
  assert.deepEqual(route('/checkout/nova'), { type: 'marketplace' });
  assert.deepEqual(route('/nao-existe'), { type: 'not-found' });
});
