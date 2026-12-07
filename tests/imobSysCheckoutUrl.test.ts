import assert from 'node:assert/strict';
import test from 'node:test';
import { imobSysCheckoutUrl, imobSysPropertyShareUrl } from '../src/utils/imobSysCheckoutUrl.ts';

test('builds an internal share link with the apartment and selected trip context', () => {
  const value = imobSysPropertyShareUrl('imobsys-crcn-1-1149', '2027-05-18', '2027-05-20', {
    adults: 2,
    children: 1,
    infants: 0,
    pets: 1,
  });

  assert.ok(value);
  const url = new URL(value, 'https://centraldereservascaldas.com');
  assert.equal(url.pathname, '/apartamento/parceiro-crcn-1-1149');
  assert.equal(url.searchParams.get('checkin'), '2027-05-18');
  assert.equal(url.searchParams.get('checkout'), '2027-05-20');
  assert.equal(url.searchParams.get('guests'), '3');
  assert.equal(url.searchParams.get('adults'), '2');
  assert.equal(url.searchParams.get('children'), '1');
  assert.equal(url.searchParams.get('infants'), '0');
  assert.equal(url.searchParams.get('pets'), '1');
});

test('does not create share links without valid property, dates, or occupancy', () => {
  const guests = { adults: 2, children: 0, infants: 0, pets: 0 };
  assert.equal(
    imobSysPropertyShareUrl('imobsys-crcn-1-abc', '2027-05-18', '2027-05-20', guests),
    null,
  );
  assert.equal(imobSysPropertyShareUrl('imobsys-crcn-1-1149', '', '', guests), null);
  assert.equal(
    imobSysPropertyShareUrl('imobsys-crcn-1-1149', '2027-05-20', '2027-05-18', guests),
    null,
  );
  assert.equal(
    imobSysPropertyShareUrl('imobsys-crcn-1-1149', '2027-05-18', '2027-05-20', {
      ...guests,
      adults: 0,
    }),
    null,
  );
  assert.equal(
    imobSysPropertyShareUrl('imobsys-crcn-1-1149', '2027-05-18', '2027-05-20', {
      ...guests,
      adults: 11,
    }),
    null,
  );
});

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
