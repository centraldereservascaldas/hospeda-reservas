import type { Property } from '../types';

export function getAccommodationIdFromPath(pathname: string): string | null {
  const reservationId = pathname.match(/^\/reservar\/([a-zA-Z0-9_-]+)(?:\/|$)/)?.[1];
  if (reservationId) return reservationId;

  const id = pathname.match(/\/(?:apartamento|apartment)\/([a-zA-Z0-9_-]+)(?:\/|$)/)?.[1];
  return id?.replace(/^parceiro-crcn-(\d+)-(\d+)$/, 'imobsys-crcn-$1-$2') ?? null;
}

export function accommodationPagePath(property: Property): string {
  const id = property.dataSource === 'imobsys-live'
    ? property.id.replace(/^imobsys-crcn-/, 'parceiro-crcn-')
    : property.staysListingId || property.id;
  const prefix = `/apartamento/${encodeURIComponent(id)}`;
  const candidate = property.publicPagePath || '';
  if (
    candidate.startsWith(`${prefix}/`) &&
    /^[a-z0-9-]+$/.test(candidate.slice(prefix.length + 1))
  ) {
    return candidate;
  }
  return prefix;
}
