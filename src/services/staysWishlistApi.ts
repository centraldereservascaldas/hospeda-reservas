import { apiFetch } from './apiFetch';

export async function getStaysSharedWishlist(short: string): Promise<string[]> {
  if (!/^[a-f0-9]{24}$/.test(short)) throw new Error('Link de lista inválido.');

  const response = await apiFetch(`/api/public/stays-wishlists/${encodeURIComponent(short)}`, {
    headers: { Accept: 'application/json' },
  });
  if (!response.ok) throw new Error('Não foi possível encontrar esta lista da Stays.');

  const body: unknown = await response.json();
  const ids = (body as { data?: { property_ids?: unknown } })?.data?.property_ids;
  if (
    !Array.isArray(ids) ||
    ids.length < 1 ||
    ids.length > 100 ||
    !ids.every((id: unknown) => typeof id === 'string' && /^[A-Za-z0-9_-]{1,80}$/.test(id))
  ) {
    throw new Error('A lista da Stays retornou dados inválidos.');
  }

  return ids;
}
