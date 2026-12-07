const IMOBSYS_PROPERTY_ID = /^imobsys-crcn-(\d{1,9})-(\d{1,12})$/;
const ISO_DATE = /^(\d{4})-(\d{2})-(\d{2})$/;

function validIsoDate(value: string): boolean {
  const match = ISO_DATE.exec(value);
  if (!match) return false;
  const [, year, month, day] = match;
  const date = new Date(Date.UTC(Number(year), Number(month) - 1, Number(day)));
  return date.toISOString().slice(0, 10) === value;
}

function toSupplierDate(value: string): string {
  const [, year, month, day] = ISO_DATE.exec(value)!;
  return `${day}-${month}-${year}`;
}

/** Build a public page on our site with the selected ImobSys property and trip context. */
export function imobSysPropertyShareUrl(
  propertyId: string,
  checkIn: string,
  checkOut: string,
  guests: { adults: number; children: number; infants: number; pets: number },
): string | null {
  const match = IMOBSYS_PROPERTY_ID.exec(propertyId);
  if (
    !match ||
    !validIsoDate(checkIn) ||
    !validIsoDate(checkOut) ||
    checkOut <= checkIn ||
    Object.values(guests).some((count) => !Number.isInteger(count) || count < 0 || count > 10) ||
    guests.adults < 1 ||
    guests.adults + guests.children + guests.infants > 10
  ) {
    return null;
  }

  const totalGuests = guests.adults + guests.children + guests.infants;
  const query = new URLSearchParams({
    checkin: checkIn,
    checkout: checkOut,
    guests: String(totalGuests),
    adults: String(guests.adults),
    children: String(guests.children),
    infants: String(guests.infants),
    pets: String(guests.pets),
  });

  return `/apartamento/parceiro-crcn-${match[1]}-${match[2]}?${query.toString()}`;
}

/** Build the public ImobSys booking URL; guest identity stays out of the URL. */
export function imobSysCheckoutUrl(
  propertyId: string,
  checkIn = '',
  checkOut = '',
  guests?: { adults: number; children: number; infants: number; pets: number },
): string | null {
  const match = IMOBSYS_PROPERTY_ID.exec(propertyId);
  if (!match) return null;

  const path = `https://reservascrcn.com.br/parceiro/${match[1]}/${match[2]}`;
  let search = '';
  if (checkIn || checkOut) {
    if (!validIsoDate(checkIn) || !validIsoDate(checkOut) || checkOut <= checkIn) return null;
    // This is the date query format emitted by the supplier's own property catalog.
    search = `?${toSupplierDate(checkIn)},${toSupplierDate(checkOut)},CALDASIN,`;
  }

  const guestParams = new URLSearchParams();
  if (guests) {
    if (
      Object.values(guests).some((count) => !Number.isInteger(count) || count < 0 || count > 50) ||
      guests.adults < 1 ||
      guests.adults + guests.children > 50
    ) {
      return null;
    }
    for (const [key, value] of [
      ['adultos', guests.adults],
      ['criancas', guests.children],
      ['bebes', guests.infants],
      ['pets', guests.pets],
    ] as const) {
      guestParams.set(key, String(value));
    }
  }

  const guestQuery = guestParams.toString();
  if (guestQuery) search += `${search ? '&' : '?'}${guestQuery}`;
  return `${path}${search}`;
}
