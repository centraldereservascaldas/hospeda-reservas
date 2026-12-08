import React, { useEffect, useState } from 'react';
import { Property, Currency } from '../../types';
import { PropertyCard } from '../property/PropertyCard';
import { Heart, Compass } from 'lucide-react';
import { crcnBackendApi } from '../../services/crcnBackendApi';
import { createSharedWishlist } from '../../services/sharedWishlistApi';

interface WishlistsViewProps {
  savedProperties: Property[];
  savedPropertyIds: string[];
  currency: Currency;
  onToggleSave: (id: string) => void;
  onSelectProperty: (property: Property) => void;
  onExploreMore: () => void;
  showTotalWithTaxes: boolean;
}

export const WishlistsView: React.FC<WishlistsViewProps> = ({
  savedProperties: catalogSavedProperties,
  savedPropertyIds,
  currency,
  onToggleSave,
  onSelectProperty,
  onExploreMore,
  showTotalWithTaxes,
}) => {
  const [loadedProperties, setLoadedProperties] = useState<Property[]>([]);
  const [loading, setLoading] = useState(false);
  const [attempt, setAttempt] = useState(0);
  const [shareLink, setShareLink] = useState('');
  const [sharing, setSharing] = useState(false);
  const [shareMessage, setShareMessage] = useState('');

  async function handleShare(): Promise<void> {
    setSharing(true);
    setShareMessage('');
    setShareLink('');
    try {
      const link = await createSharedWishlist(savedPropertyIds);
      setShareLink(link);
      try {
        await navigator.clipboard.writeText(link);
        setShareMessage('Link copiado. Envie para quem quiser compartilhar.');
      } catch {
        setShareMessage('Link criado. Copie o endereço abaixo para compartilhar.');
      }
    } catch {
      setShareMessage('Não foi possível criar o link. Tente novamente.');
    } finally {
      setSharing(false);
    }
  }
  const missingIds = savedPropertyIds.filter(
    (id) => !catalogSavedProperties.some((property) => property.id === id),
  );
  const missingKey = JSON.stringify(missingIds);

  useEffect(() => {
    const ids: string[] = JSON.parse(missingKey);
    if (ids.length === 0) {
      setLoadedProperties([]);
      setLoading(false);
      return;
    }
    let cancelled = false;
    setLoading(true);
    void Promise.all(ids.map((id) => crcnBackendApi.getAccommodationById(id)))
      .then((properties) => {
        if (!cancelled)
          setLoadedProperties(
            properties.filter((property): property is Property => property !== null),
          );
      })
      .catch(() => {
        if (!cancelled) setLoadedProperties([]);
      })
      .finally(() => {
        if (!cancelled) setLoading(false);
      });
    return () => {
      cancelled = true;
    };
  }, [missingKey, attempt]);

  const savedProperties = savedPropertyIds.length
    ? savedPropertyIds.flatMap((id) => {
        const property =
          catalogSavedProperties.find((item) => item.id === id) ??
          loadedProperties.find((item) => item.id === id);
        return property ? [property] : [];
      })
    : catalogSavedProperties;
  const unavailableCount = savedPropertyIds.length - savedProperties.length;
  const unavailableIds = savedPropertyIds.filter(
    (id) => !savedProperties.some((property) => property.id === id),
  );

  return (
    <div className="max-w-7xl mx-auto px-(--layout-page-gutter) py-10 [@media(max-height:640px)]:py-6 [@media(max-height:400px)]:py-1 min-h-[75vh]">
      <div className="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4 pb-8 [@media(max-height:400px)]:gap-2 [@media(max-height:400px)]:pb-1 [@media(min-width:480px)_and_(max-height:400px)]:flex-row [@media(min-width:480px)_and_(max-height:400px)]:items-center border-b border-neutral-100">
        <div>
          <h1 className="text-page-title sm:text-page-title-wide font-extrabold text-neutral-900 tracking-tight">
            Lugares Favoritos
          </h1>
          <p className="text-xs sm:text-sm text-neutral-500 mt-1 [@media(max-height:400px)]:hidden">
            Espaços que você salvou para suas próximas aventuras e escapadas de fim de semana.
          </p>
        </div>

        <button
          onClick={onExploreMore}
          className={`flex min-h-11 items-center gap-2 rounded-full bg-neutral-900 px-5 py-2.5 text-sm font-bold text-white shadow-sm transition-all hover:bg-black cursor-pointer ${savedProperties.length === 0 ? '[@media(max-height:400px)]:hidden' : ''}`}
        >
          <Compass className="w-4 h-4" />
          <span>Explorar mais lugares</span>
        </button>
      </div>

      {savedPropertyIds.length > 0 && (
        <div className="mt-6 space-y-2">
          <button
            type="button"
            disabled={sharing || savedPropertyIds.length > 50}
            onClick={() => void handleShare()}
            className="min-h-11 rounded-full bg-orange-600 px-5 py-2 font-bold text-white disabled:opacity-50"
          >
            {sharing ? 'Criando link…' : 'Compartilhar lista'}
          </button>
          <p className="text-sm text-neutral-600">
            O link mostra uma cópia desta lista. Mudanças posteriores exigem um novo link.
          </p>
          {savedPropertyIds.length > 50 && <p>Compartilhe até 50 imóveis por lista.</p>}
          {shareMessage && <p role="status">{shareMessage}</p>}
          {shareLink && (
            <label className="block">
              Link da lista{' '}
              <input
                className="block w-full rounded border p-2"
                readOnly
                value={shareLink}
                onFocus={(event) => event.currentTarget.select()}
              />
            </label>
          )}
        </div>
      )}

      {loading && <p role="status">Carregando seus favoritos…</p>}
      {!loading && unavailableCount > 0 && (
        <div role="status">
          <p>
            Não foi possível carregar{' '}
            {unavailableCount === 1 ? 'um imóvel salvo' : `${unavailableCount} imóveis salvos`}{' '}
            agora. Seus favoritos continuam salvos neste navegador.
          </p>
          <button
            type="button"
            className="min-h-11 underline"
            onClick={() => setAttempt((value) => value + 1)}
          >
            Tentar novamente
          </button>
          {unavailableIds.map((id) => (
            <div key={id}>
              <span>Imóvel {id}</span>{' '}
              <button type="button" className="min-h-11 underline" onClick={() => onToggleSave(id)}>
                Remover dos favoritos
              </button>
            </div>
          ))}
        </div>
      )}
      {savedProperties.length === 0 && savedPropertyIds.length === 0 ? (
        <div className="text-center py-20 [@media(max-height:640px)]:py-6 [@media(max-height:400px)]:-mt-5 [@media(max-height:400px)]:py-1 max-w-md mx-auto space-y-4 [@media(max-height:640px)]:space-y-3 [@media(max-height:400px)]:space-y-0">
          <div className="w-16 h-16 [@media(max-height:400px)]:w-8 [@media(max-height:400px)]:h-8 rounded-full bg-orange-50 text-orange-500 flex items-center justify-center mx-auto border border-orange-200/60 shadow-xs">
            <Heart className="w-8 h-8 [@media(max-height:400px)]:w-4 [@media(max-height:400px)]:h-4 fill-orange-500 text-orange-500" />
          </div>
          <h3 className="text-lg [@media(max-height:400px)]:text-base [@media(max-height:400px)]:leading-tight font-bold text-neutral-900">
            Sua lista de favoritos está vazia
          </h3>
          <p className="text-xs [@media(max-height:400px)]:sr-only text-neutral-500">
            Enquanto navega, clique no ícone de coração nos anúncios que mais gostar para salvá-los
            aqui.
          </p>
          <button
            onClick={onExploreMore}
            className="inline-flex min-h-11 items-center justify-center rounded-full bg-gradient-to-r from-orange-500 to-amber-500 px-7 py-3 [@media(max-height:400px)]:py-2 text-sm font-extrabold text-white shadow-md shadow-orange-500/25 transition-all hover:from-orange-600 hover:to-amber-600 hover:scale-105 active:scale-95 cursor-pointer"
          >
            Começar a explorar
          </button>
        </div>
      ) : savedProperties.length > 0 ? (
        <div className="mt-8 [@media(max-height:400px)]:mt-1">
          <p className="text-xs text-neutral-500 mb-6 [@media(max-height:400px)]:mb-1 font-semibold">
            {savedProperties.length} acomodaç
            {savedProperties.length === 1 ? 'ão salva' : 'ões salvas'}
          </p>
          <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-6 [@media(max-height:400px)]:gap-3 [@media(min-width:480px)_and_(max-height:400px)]:grid-cols-2">
            {savedProperties.map((prop) => (
              <PropertyCard
                key={prop.id}
                property={prop}
                currency={currency}
                isSaved={true}
                onToggleSave={onToggleSave}
                onSelectProperty={onSelectProperty}
                showTotalWithTaxes={showTotalWithTaxes}
              />
            ))}
          </div>
        </div>
      ) : null}
    </div>
  );
};
