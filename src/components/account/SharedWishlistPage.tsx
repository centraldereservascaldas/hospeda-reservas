import { useEffect, useState } from 'react';
import type { Property } from '../../types';
import { crcnBackendApi } from '../../services/crcnBackendApi';
import { getSharedWishlist } from '../../services/sharedWishlistApi';
import { getStaysSharedWishlist } from '../../services/staysWishlistApi';
import { accommodationPagePath } from '../../utils/accommodationPageUrl';
import { getPublicPropertyTitle } from '../../utils/publicPropertyTitle';
import { isSafeMediaUrl } from '../../utils/propertyMedia';

export default function SharedWishlistPage({
  token,
  staysShort,
}: {
  token?: string;
  staysShort?: string;
}) {
  const [status, setStatus] = useState<'loading' | 'error' | 'ready'>('loading');
  const [properties, setProperties] = useState<Property[]>([]);
  const [missing, setMissing] = useState(0);

  useEffect(() => {
    let cancelled = false;
    setStatus('loading');
    const getIds = token
      ? getSharedWishlist(token)
      : staysShort
        ? getStaysSharedWishlist(staysShort)
        : Promise.reject(new Error('Link de lista inválido.'));
    void getIds
      .then(async (ids) => {
        if (staysShort) {
          const catalog = await crcnBackendApi.getAccommodations();
          const found = ids.flatMap((id) => {
            const property = catalog.find((item) => item.id === id || item.staysListingId === id);
            return property ? [property] : [];
          });
          return { found, missingCount: ids.length - found.length };
        }

        const results = await Promise.allSettled(
          ids.map((id) => crcnBackendApi.getAccommodationById(id, { allowFixtureFallback: false })),
        );
        const found = results.flatMap((result) =>
          result.status === 'fulfilled' && result.value ? [result.value] : [],
        );
        return { found, missingCount: ids.length - found.length };
      })
      .then(({ found, missingCount }) => {
        if (cancelled) return;
        setProperties(found);
        setMissing(missingCount);
        setStatus('ready');
      })
      .catch(() => {
        if (!cancelled) setStatus('error');
      });
    return () => {
      cancelled = true;
    };
  }, [token, staysShort]);

  return (
    <main className="mx-auto min-h-screen max-w-7xl px-5 py-10">
      <a href="/" className="text-orange-700 underline">
        Explorar acomodações
      </a>
      <h1 className="mt-6 text-3xl font-bold">
        {staysShort ? 'Lista de favoritos da Stays' : 'Lista de favoritos compartilhada'}
      </h1>
      <p className="mt-2 text-neutral-600">
        Confira os lugares escolhidos. Preços e disponibilidade dependem das datas da busca.
      </p>
      {status === 'loading' && (
        <p role="status" className="mt-6">
          Carregando a lista…
        </p>
      )}
      {status === 'error' && (
        <p role="alert" className="mt-6">
          Não foi possível abrir esta lista. Confira o link e tente novamente.
        </p>
      )}
      {status === 'ready' && (
        <>
          {missing > 0 && (
            <p role="status" className="mt-6">
              {missing}{' '}
              {missing === 1
                ? 'imóvel não pôde ser carregado'
                : 'imóveis não puderam ser carregados'}{' '}
              agora.
            </p>
          )}
          <ul className="mt-8 grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-4">
            {properties.map((property) => (
              <li key={property.id}>
                <a
                  href={accommodationPagePath(property)}
                  aria-label={`Ver acomodação: ${getPublicPropertyTitle(property.title)}`}
                  className="block rounded-xl border border-neutral-200 p-3 focus-visible:outline-2 focus-visible:outline-orange-600"
                >
                  {property.images[0] && isSafeMediaUrl(property.images[0]) && (
                    <img
                      className="aspect-4/3 w-full rounded-lg object-cover"
                      src={property.images[0]}
                      alt=""
                      loading="lazy"
                    />
                  )}
                  <h2 className="mt-3 font-bold">{getPublicPropertyTitle(property.title)}</h2>
                  <p className="text-sm text-neutral-600">{property.location.city}</p>
                </a>
              </li>
            ))}
          </ul>
          {properties.length === 0 && missing === 0 && (
            <p className="mt-8 text-neutral-600">Esta lista não tem acomodações disponíveis.</p>
          )}
        </>
      )}
    </main>
  );
}
