import { apiFetch } from './apiFetch';

export async function createSharedWishlist(propertyIds: string[]): Promise<string> {
  const response = await apiFetch('/api/shared-wishlists', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({ property_ids: propertyIds }),
  });
  if (!response.ok) throw new Error('Não foi possível criar o link agora.');
  const body: unknown = await response.json();
  const token = (body as { data?: { token?: unknown } })?.data?.token;
  if (typeof token !== 'string' || !/^[a-f0-9]{64}$/.test(token))
    throw new Error('Resposta inválida.');
  return `${window.location.origin}/favoritos/${token}`;
}

export async function getSharedWishlist(token: string): Promise<string[]> {
  const response = await apiFetch(`/api/shared-wishlists/${encodeURIComponent(token)}`, {
    headers: { Accept: 'application/json' },
  });
  if (!response.ok) throw new Error('Não foi possível encontrar esta lista.');
  const body: unknown = await response.json();
  const ids = (body as { data?: { property_ids?: unknown } })?.data?.property_ids;
  if (
    !Array.isArray(ids) ||
    ids.length < 1 ||
    ids.length > 50 ||
    !ids.every((id: unknown) => typeof id === 'string' && /^[A-Za-z0-9_-]{1,100}$/.test(id))
  ) {
    throw new Error('Lista inválida.');
  }
  return ids;
}
