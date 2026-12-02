import assert from 'node:assert/strict';
import test from 'node:test';
import { partnerCheckoutUrl } from '../src/utils/partnerCheckoutUrl';

test('partnerCheckoutUrl preserves property, selected dates, guests, quoted amount, and title', () => {
  const url = partnerCheckoutUrl({
    propertyId: 'imobsys-crcn-2-663',
    from: '2027-05-17',
    to: '2027-05-19',
    guests: 2,
    baseCents: 52300,
    title: 'Apartamento 101',
  });

  assert.ok(url);
  const parsed = new URL(url!, 'https://centraldereservascaldas.com');
  assert.equal(parsed.pathname, '/checkout/imobsys');
  assert.equal(parsed.searchParams.get('propertyId'), 'imobsys-crcn-2-663');
  assert.equal(parsed.searchParams.get('from'), '2027-05-17');
  assert.equal(parsed.searchParams.get('to'), '2027-05-19');
  assert.equal(parsed.searchParams.get('guests'), '2');
  assert.equal(parsed.searchParams.get('baseCents'), '52300');
  assert.equal(parsed.searchParams.get('title'), 'Apartamento 101');
});

test('partnerCheckoutUrl rejects malformed property IDs, periods, guests, and amounts', () => {
  const valid = {
    propertyId: 'imobsys-crcn-2-663',
    from: '2027-05-17',
    to: '2027-05-19',
    guests: 2,
    baseCents: 52300,
    title: 'Apartamento 101',
  };

  assert.equal(partnerCheckoutUrl({ ...valid, propertyId: '663' }), null);
  assert.equal(partnerCheckoutUrl({ ...valid, to: '2027-05-17' }), null);
  assert.equal(partnerCheckoutUrl({ ...valid, from: '2027-02-30' }), null);
  assert.equal(partnerCheckoutUrl({ ...valid, guests: 0 }), null);
  assert.equal(partnerCheckoutUrl({ ...valid, baseCents: 0 }), null);
  assert.equal(partnerCheckoutUrl({ ...valid, baseCents: 100_000_001 }), null);
});
