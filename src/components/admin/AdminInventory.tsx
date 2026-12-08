import { useState, type FormEvent } from 'react';
import { Button } from '../Button';
import { InlineNotice } from '../InlineNotice';
import {
  AdminHeading,
  AdminPager,
  AdminPanel,
  AdminState,
  AdminTable,
  DetailFields,
  field,
  labelClass,
} from './AdminUi';
import { AdminReviews } from './AdminGrowth';
import {
  adminWrite,
  currency,
  localDate,
  queryPath,
  useAdminQuery,
  type AdminPage,
} from './adminData';

interface PropertySummary {
  id: string;
  name: string;
  city: string;
  listingIds: string[];
}
interface ListingSummary {
  id: string;
  name: string;
  city: string;
  propertyId: string;
  maxGuests: number | null;
  bedrooms: number | null;
}
interface Catalog {
  properties: PropertySummary[];
  listings: ListingSummary[];
  syncedAt: string;
}
interface Content {
  title: string;
  description: string;
  status: string | null;
  cover: string | null;
  version: string;
  images: { id: string; url: string }[];
}
type Selection = { kind: 'properties' | 'listings'; id: string; name: string };
type InventoryTab = 'content' | 'calendar' | 'reservations' | 'reviews';
type Stay = {
  id: string;
  checkIn: string | null;
  checkOut: string | null;
  status: string | null;
  localStatus?: string;
};
type CalendarDay = {
  date: string;
  avail: number;
  closedToArrival?: boolean;
  closedToDeparture?: boolean;
  prices?: { minStay?: number; _mcval?: Record<string, number> }[];
};
const match = (value: string) =>
  value
    .toLowerCase()
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '');
const stateNames: Record<string, string> = {
  active: 'Ativo',
  inactive: 'Inativo',
  draft: 'Rascunho',
  booked: 'Confirmada',
  reserved: 'Pré-reserva',
  canceled: 'Cancelada',
  blocked: 'Bloqueada',
  maintenance: 'Manutenção',
};

function ContentEditor({
  content,
  path,
  afterSave,
}: {
  content: Content;
  path: string;
  afterSave: () => void;
}) {
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState('');
  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const data = new FormData(event.currentTarget);
    const image = data.get('image');
    const upload = image instanceof File && image.size > 0;
    if (!upload) {
      data.delete('image');
      data.delete('cover');
    } else if (data.get('cover') === 'on') data.set('cover', '1');
    data.set('version', content.version);
    setBusy(true);
    setMessage('');
    try {
      await adminWrite(path, 'POST', data);
      afterSave();
    } catch (error) {
      setMessage(error instanceof Error ? error.message : 'Não foi possível atualizar a Stays.');
    } finally {
      setBusy(false);
    }
  }

  return (
    <form
      onSubmit={(event) => void submit(event)}
      className="grid gap-4 border-t border-neutral-200 p-4 sm:p-5"
    >
      <label className={labelClass}>
        Título em português
        <input
          className={field}
          name="title"
          defaultValue={content.title}
          required
          maxLength={200}
        />
      </label>
      <label className={labelClass}>
        Descrição em português
        <textarea
          className={field}
          name="description"
          defaultValue={content.description}
          rows={5}
          maxLength={12000}
        />
      </label>
      <label className={labelClass}>
        Adicionar foto
        <input
          className={field}
          type="file"
          name="image"
          accept="image/jpeg,image/png,image/webp"
          aria-describedby="admin-photo-help"
        />
      </label>
      <p className="text-xs text-neutral-600" id="admin-photo-help">
        JPEG, PNG ou WebP de até 5 MB. A imagem é adicionada à galeria da Stays.
      </p>
      <label className="flex items-center gap-2 text-sm">
        <input type="checkbox" name="cover" />
        Usar a nova foto como capa
      </label>
      {message && (
        <InlineNotice variant="error" role="alert">
          {message}
        </InlineNotice>
      )}
      <div>
        <Button type="submit" loading={busy} loadingLabel="Enviando à Stays">
          Salvar na Stays
        </Button>
      </div>
    </form>
  );
}

function CatalogContent({ entity, editable }: { entity: Selection; editable: boolean }) {
  const path = '/api/admin/catalog/' + entity.kind + '/' + encodeURIComponent(entity.id);
  const [revision, setRevision] = useState(0);
  const result = useAdminQuery<{ item: Content }>(path, revision);
  const item = result?.data?.item;
  return (
    <AdminPanel
      title={entity.kind === 'properties' ? 'Conteúdo da propriedade' : 'Conteúdo da acomodação'}
      action={
        <Button size="small" variant="secondary" onClick={() => setRevision((value) => value + 1)}>
          Recarregar da Stays
        </Button>
      }
    >
      {item ? (
        <>
          <DetailFields
            fields={[
              ['Título', item.title],
              ['Status na Stays', item.status ? (stateNames[item.status] ?? item.status) : null],
            ]}
          />
          <div className="grid gap-3 px-4 pb-4 sm:px-5">
            {revision > 0 && (
              <p className="text-xs text-neutral-600" role="status">
                Dados relidos na Stays.
              </p>
            )}
            {item.description && (
              <p className="whitespace-pre-wrap text-sm text-neutral-700">{item.description}</p>
            )}
            {item.images.length > 0 && (
              <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                {item.images.map((image) => (
                  <figure key={image.url}>
                    <img
                      src={image.url}
                      alt=""
                      width={240}
                      height={160}
                      loading="lazy"
                      className="aspect-[3/2] w-full rounded-xl object-cover"
                      referrerPolicy="no-referrer"
                    />
                    {image.id && image.id === item.cover && (
                      <figcaption className="mt-1 text-xs font-semibold text-neutral-600">
                        Capa atual
                      </figcaption>
                    )}
                  </figure>
                ))}
              </div>
            )}
          </div>
          {editable && (
            <ContentEditor
              key={item.version}
              content={item}
              path={path}
              afterSave={() => setRevision((value) => value + 1)}
            />
          )}
        </>
      ) : (
        <AdminState error={result?.error} loading="Consultando conteúdo na Stays…" />
      )}
    </AdminPanel>
  );
}

function ListingSchedule({ id, showReservations }: { id: string; showReservations: boolean }) {
  const [dates, setDates] = useState({ from: '', to: '' });
  const [page, setPage] = useState(1);
  const path = '/api/admin/catalog/listings/' + encodeURIComponent(id);
  const calendar = useAdminQuery<{ data: CalendarDay[]; meta: { fetchedAt: string } }>(
    showReservations ? null : queryPath(path + '/calendar', dates),
  );
  const reservations = useAdminQuery<AdminPage<Stay>>(
    !showReservations ? null : queryPath(path + '/reservations', { ...dates, page }),
  );
  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const values = new FormData(event.currentTarget);
    setDates({ from: String(values.get('from') ?? ''), to: String(values.get('to') ?? '') });
    setPage(1);
  }
  return (
    <AdminPanel
      title={
        showReservations ? 'Reservas da acomodação na Stays' : 'Disponibilidade e tarifas na Stays'
      }
    >
      <form onSubmit={submit} className="flex flex-wrap items-end gap-3 p-4 sm:p-5">
        <label className={labelClass}>
          Início
          <input type="date" name="from" className={field} required />
        </label>
        <label className={labelClass}>
          Fim
          <input type="date" name="to" className={field} required />
        </label>
        <Button type="submit" variant="secondary">
          Consultar período
        </Button>
        {!dates.from && (
          <p className="text-xs text-neutral-600">Exibindo a janela inicial de 14 dias.</p>
        )}
      </form>
      {showReservations ? (
        reservations?.data?.items.length ? (
          <>
            <AdminTable
              columns={['Reserva', 'Check-in', 'Check-out', 'Situação na Stays', 'Pedido local']}
            >
              {reservations.data.items.map((stay) => (
                <tr key={stay.id}>
                  <td className="font-bold">{stay.id}</td>
                  <td>{localDate(stay.checkIn)}</td>
                  <td>{localDate(stay.checkOut)}</td>
                  <td>{stay.status ? (stateNames[stay.status] ?? stay.status) : 'Indisponível'}</td>
                  <td>
                    {stay.localStatus
                      ? (stateNames[stay.localStatus] ?? stay.localStatus)
                      : 'Sem pedido associado'}
                  </td>
                </tr>
              ))}
            </AdminTable>
            <AdminPager page={page} more={reservations.data.hasMore} setPage={setPage} />
          </>
        ) : (
          <AdminState
            error={reservations?.error}
            loading={!reservations ? 'Consultando reservas na Stays…' : undefined}
          />
        )
      ) : calendar?.data?.data.length ? (
        <>
          <p className="px-4 pb-3 text-xs text-neutral-600">
            Consulta da Stays em {localDate(calendar.data.meta.fetchedAt)}.
          </p>
          <AdminTable columns={['Dia', 'Vagas', 'Diárias em BRL', 'Restrições']}>
            {calendar.data.data.map((day) => (
              <tr key={day.date}>
                <td>{localDate(day.date)}</td>
                <td>{day.avail}</td>
                <td>
                  {day.prices
                    ?.filter((price) => typeof price._mcval?.BRL === 'number')
                    .map((price) =>
                      [
                        currency(price._mcval?.BRL),
                        price.minStay ? 'mín. ' + price.minStay + ' noites' : null,
                      ]
                        .filter(Boolean)
                        .join(' · '),
                    )
                    .join(' / ') || 'Sem tarifa retornada'}
                </td>
                <td>
                  {[
                    day.closedToArrival ? 'Entrada fechada' : '',
                    day.closedToDeparture ? 'Saída fechada' : '',
                  ]
                    .filter(Boolean)
                    .join(' · ') || 'Sem restrição indicada'}
                </td>
              </tr>
            ))}
          </AdminTable>
        </>
      ) : (
        <AdminState
          error={calendar?.error}
          loading={!calendar ? 'Consultando calendário e tarifas…' : undefined}
        />
      )}
    </AdminPanel>
  );
}

export function AdminInventory({ canEdit, canReview }: { canEdit: boolean; canReview: boolean }) {
  const [query, setQuery] = useState('');
  const [property, setProperty] = useState<PropertySummary | null>(null);
  const [entity, setEntity] = useState<Selection | null>(null);
  const [tab, setTab] = useState<InventoryTab>('content');
  const result = useAdminQuery<Catalog>('/api/admin/catalog');
  const catalog = result?.data;
  const tabs: [InventoryTab, string][] = [
    ['content', 'Conteúdo e fotos'],
    ['calendar', 'Calendário e tarifas'],
    ['reservations', 'Reservas da Stays'],
  ];
  if (canReview) tabs.push(['reviews', 'Avaliações']);
  function open(item: Selection) {
    setEntity(item);
    setTab('content');
  }
  function labelListing(item: ListingSummary) {
    return (
      <li
        key={item.id}
        className="flex flex-wrap items-center justify-between gap-2 px-4 py-3 sm:px-5"
      >
        <div>
          <strong className="text-sm">{item.name}</strong>
          <p className="text-xs text-neutral-600">
            {item.id}
            {item.maxGuests ? ' · Até ' + item.maxGuests + ' hóspedes' : ''}
          </p>
        </div>
        <Button
          size="small"
          variant="secondary"
          onClick={() => open({ kind: 'listings', id: item.id, name: item.name })}
        >
          Abrir acomodação
        </Button>
      </li>
    );
  }
  if (entity)
    return (
      <>
        <AdminHeading
          title={entity.name}
          detail={entity.id + ' · Stays'}
          action={
            <Button variant="secondary" onClick={() => setEntity(null)}>
              Voltar
            </Button>
          }
        />
        {entity.kind === 'listings' && (
          <div className="flex flex-wrap gap-2" role="group" aria-label="Áreas da acomodação">
            {tabs.map(([key, name]) => (
              <Button
                key={key}
                size="small"
                variant={tab === key ? 'primary' : 'secondary'}
                aria-pressed={tab === key}
                onClick={() => setTab(key)}
              >
                {name}
              </Button>
            ))}
          </div>
        )}
        {tab === 'content' ? (
          <CatalogContent key={entity.id} entity={entity} editable={canEdit} />
        ) : tab === 'reviews' ? (
          <AdminReviews canModerate={false} listing={entity.id} />
        ) : (
          <ListingSchedule
            key={entity.id}
            id={entity.id}
            showReservations={tab === 'reservations'}
          />
        )}
      </>
    );
  if (property)
    return (
      <>
        <AdminHeading
          title={property.name}
          detail={property.city}
          action={
            <Button variant="secondary" onClick={() => setProperty(null)}>
              Todas as propriedades
            </Button>
          }
        />
        <AdminPanel
          title="Acomodações"
          action={
            <Button
              variant="secondary"
              size="small"
              onClick={() => open({ kind: 'properties', id: property.id, name: property.name })}
            >
              Editar conteúdo da propriedade
            </Button>
          }
        >
          <ul className="divide-y divide-neutral-100">
            {catalog?.listings
              .filter((item) => property.listingIds.includes(item.id))
              .map(labelListing)}
          </ul>
          {property.listingIds.length === 0 && (
            <AdminState empty="Nenhuma acomodação vinculada neste catálogo." />
          )}
        </AdminPanel>
      </>
    );
  const term = match(query.trim());
  const properties =
    catalog?.properties.filter((item) =>
      match(
        [
          item.name,
          item.city,
          item.id,
          ...catalog.listings
            .filter((listing) => listing.propertyId === item.id)
            .map((listing) => listing.name),
        ].join(' '),
      ).includes(term),
    ) ?? [];
  const independent =
    catalog?.listings.filter(
      (item) =>
        !catalog.properties.some((entry) => entry.id === item.propertyId) &&
        match([item.name, item.city, item.id].join(' ')).includes(term),
    ) ?? [];
  return (
    <>
      <AdminHeading
        title="Propriedades"
        detail="Empreendimentos, acomodações e anúncios sincronizados com a Stays."
      />
      <AdminPanel title="Catálogo ativo">
        <div className="grid gap-3 p-4 sm:p-5">
          <label className={labelClass}>
            Buscar propriedade ou acomodação
            <input
              className={field}
              value={query}
              onChange={(event) => setQuery(event.target.value)}
              placeholder="Empreendimento, acomodação ou cidade"
            />
          </label>
          {catalog?.syncedAt && (
            <p className="text-xs text-neutral-600">
              Última sincronização {localDate(catalog.syncedAt)}.
            </p>
          )}
        </div>
        {catalog ? (
          properties.length > 0 ? (
            <ul className="divide-y divide-neutral-100 border-t border-neutral-200">
              {properties.map((item) => (
                <li
                  key={item.id}
                  className="flex flex-wrap items-center justify-between gap-2 px-4 py-3 sm:px-5"
                >
                  <div>
                    <strong className="text-sm">{item.name}</strong>
                    <p className="text-xs text-neutral-600">
                      {item.city || 'Localização indisponível'} · {item.listingIds.length}{' '}
                      acomodações
                    </p>
                  </div>
                  <Button size="small" variant="secondary" onClick={() => setProperty(item)}>
                    Abrir propriedade
                  </Button>
                </li>
              ))}
            </ul>
          ) : (
            <AdminState empty="Nenhuma propriedade encontrada." />
          )
        ) : (
          <AdminState error={result?.error} loading="Consultando catálogo…" />
        )}
      </AdminPanel>
      {independent.length > 0 && (
        <AdminPanel title="Acomodações sem propriedade vinculada">
          <ul className="divide-y divide-neutral-100">{independent.map(labelListing)}</ul>
        </AdminPanel>
      )}
    </>
  );
}
