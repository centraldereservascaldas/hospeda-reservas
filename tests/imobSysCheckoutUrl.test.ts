import assert from 'node:assert/strict';
import test from 'node:test';
import { imobSysCheckoutUrl } from '../src/utils/imobSysCheckoutUrl.ts';

test('builds the supplier reservation URL with dates and guest counts', () => {
  const value = imobSysCheckoutUrl('imobsys-crcn-1-1149', '2027-05-18', '2027-05-20', {
    adults: 2,
    children: 1,
    infants: 0,
    pets: 1,
  });

  assert.ok(value);
  const url = new URL(value);
  assert.equal(url.origin, 'https://reservascrcn.com.br');
  assert.equal(url.pathname, '/parceiro/1/1149');
  assert.ok(url.search.startsWith('?18-05-2027,20-05-2027,CALDASIN,&'));
  assert.equal(url.searchParams.get('adultos'), '2');
  assert.equal(url.searchParams.get('criancas'), '1');
  assert.equal(url.searchParams.get('bebes'), '0');
  assert.equal(url.searchParams.get('pets'), '1');
  assert.match(decodeURIComponent(url.search), /18-05-2027,20-05-2027,CALDASIN,/);
});

test('does not create supplier links for malformed properties or invalid dates', () => {
  assert.equal(imobSysCheckoutUrl('imobsys-crcn-1-abc'), null);
  assert.equal(imobSysCheckoutUrl('imobsys-crcn-1-1149', '2027-02-30', '2027-03-02'), null);
  assert.equal(imobSysCheckoutUrl('imobsys-crcn-1-1149', '2027-05-20', '2027-05-18'), null);
});

test('rejects guest counts that cannot be represented safely', () => {
  assert.equal(
    imobSysCheckoutUrl('imobsys-crcn-1-1149', '2027-05-18', '2027-05-20', {
      adults: 0,
      children: 1,
      infants: 0,
      pets: 0,
    }),
    null,
  );
});
