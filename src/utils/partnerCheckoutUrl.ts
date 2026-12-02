const PROPERTY_ID = /^imobsys-crcn-[1-9]\d{0,8}-[1-9]\d{0,11}$/;
const ISO_DATE = /^\d{4}-\d{2}-\d{2}$/;

function isValidDate(value: string): boolean {
  if (!ISO_DATE.test(value)) return false;
  const date = new Date(`${value}T00:00:00.000Z`);
  return Number.isFinite(date.getTime()) && date.toISOString().slice(0, 10) === value;
}

export function partnerCheckoutUrl(input: {
  propertyId: string;
  from: string;
  to: string;
  guests: number;
  baseCents: number;
  title: string;
}): string | null {
  if (
    !PROPERTY_ID.test(input.propertyId) ||
    !isValidDate(input.from) ||
    !isValidDate(input.to) ||
    input.to <= input.from ||
    !Number.isInteger(input.guests) ||
    input.guests < 1 ||
    input.guests > 10 ||
    !Number.isSafeInteger(input.baseCents) ||
    input.baseCents < 1 ||
    input.baseCents > 100_000_000 ||
    !input.title.trim()
  ) {
    return null;
  }

  const query = new URLSearchParams({
    propertyId: input.propertyId,
    from: input.from,
    to: input.to,
    guests: String(input.guests),
    baseCents: String(input.baseCents),
    title: input.title.trim().slice(0, 150),
  });
  return `/checkout/imobsys?${query.toString()}`;
}
