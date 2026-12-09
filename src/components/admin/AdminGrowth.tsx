import { useState, type FormEvent } from 'react';
import { Button } from '../Button';
import { InlineNotice } from '../InlineNotice';
import { StatusBadge } from '../StatusBadge';
import {
  AdminHeading,
  AdminPager,
  AdminPanel,
  AdminState,
  AdminTable,
  field,
  labelClass,
} from './AdminUi';
import {
  adminWrite,
  brNumber,
  localDate,
  queryPath,
  useAdminQuery,
  type AdminPage,
} from './adminData';

interface SiteMetrics {
  available: boolean;
  sessions: number;
  from: string;
  through: string;
  metrics: Record<'visit' | 'view_item' | 'reserve_click' | 'checkout_loaded', number>;
  ranking: { id: string; name: string | null; views: number }[];
}

export function AdminOverview({
  metrics,
  finance,
  reviews,
}: {
  metrics: boolean;
  finance: boolean;
  reviews: boolean;
}) {
  const [days, setDays] = useState(7);
  const result = useAdminQuery<SiteMetrics>(
    metrics ? queryPath('/api/admin/metrics', { days }) : null,
  );
  const measured = result?.data;
  const steps = measured
    ? ([
        ['Visitantes medidos', measured.metrics.visit],
        ['Visualizaram uma acomodação', measured.metrics.view_item],
        ['Clicaram em Reservar', measured.metrics.reserve_click],
        ['Abriram o checkout', measured.metrics.checkout_loaded],
      ] as const)
    : [];
  const scale = Math.max(1, ...steps.map(([, value]) => value));
  return (
    <>
      <AdminHeading
        title="Visão geral"
        detail="Operação de reservas e atividade medida no site."
        action={
          metrics && (
            <label className={labelClass}>
              Período
              <select
                className={field}
                value={days}
                onChange={(event) => setDays(Number(event.target.value))}
              >
                <option value={7}>Últimos 7 dias</option>
                <option value={30}>Últimos 30 dias</option>
              </select>
            </label>
          )
        }
      />
      {(finance || reviews) && (
        <div className="flex flex-wrap gap-2">
          {finance && (
            <a
              href="/admin/financeiro"
              className="rounded-full border border-neutral-300 bg-white px-4 py-2.5 text-sm font-bold hover:bg-orange-50"
            >
              Consultar transações
            </a>
          )}
          {reviews && (
            <a
              href="/admin/avaliacoes"
              className="rounded-full border border-neutral-300 bg-white px-4 py-2.5 text-sm font-bold hover:bg-orange-50"
            >
              Abrir avaliações
            </a>
          )}
        </div>
      )}
      {metrics &&
        (measured?.available ? (
          <>
            <div className="grid gap-3 sm:grid-cols-3">
              {(
                [
                  ['Visitas · sessões', measured.sessions],
                  ['Visitantes medidos', measured.metrics.visit],
                  ['Pessoas no checkout', measured.metrics.checkout_loaded],
                ] as const
              ).map(([label, count]) => (
                <div
                  key={label}
                  className="rounded-2xl border border-neutral-200 bg-white p-4 shadow-sm"
                >
                  <p className="text-xs font-semibold text-neutral-600">{label}</p>
                  <strong className="mt-1 block text-2xl font-extrabold tabular-nums">
                    {brNumber.format(count)}
                  </strong>
                </div>
              ))}
            </div>
            <AdminPanel
              title="Etapas da reserva"
              action={
                <span className="text-xs text-neutral-600">
                  {localDate(measured.from)} a {localDate(measured.through)}
                </span>
              }
            >
              <ul className="grid gap-3 p-4 sm:p-5">
                {steps.map(([label, count]) => (
                  <li key={label}>
                    <div className="flex justify-between gap-2 text-sm">
                      <span>{label}</span>
                      <strong className="tabular-nums">{brNumber.format(count)}</strong>
                    </div>
                    <div
                      aria-hidden="true"
                      className="mt-1 h-1.5 overflow-hidden rounded-full bg-neutral-100"
                    >
                      <div
                        className="h-full rounded-full bg-orange-700"
                        style={{ width: (count / scale) * 100 + '%' }}
                      />
                    </div>
                  </li>
                ))}
              </ul>
              <p className="border-t border-neutral-100 px-4 py-3 text-xs text-neutral-600">
                Pessoas distintas em cada etapa. A medição do Hospeda considera atividade com
                consentimento de análise.
              </p>
            </AdminPanel>
            <AdminPanel title="Acomodações mais vistas">
              {measured.ranking.length ? (
                <AdminTable columns={['Acomodação', 'Visualizações']}>
                  {measured.ranking.map((item) => (
                    <tr key={item.id}>
                      <td>
                        <strong>{item.name ?? item.id}</strong>
                        <span className="block text-xs text-neutral-600">
                          {item.name ? item.id : ''}
                        </span>
                      </td>
                      <td className="font-bold tabular-nums">{brNumber.format(item.views)}</td>
                    </tr>
                  ))}
                </AdminTable>
              ) : (
                <AdminState empty="Nenhuma visualização medida no período." />
              )}
            </AdminPanel>
          </>
        ) : (
          <AdminPanel title="Métricas do site">
            <AdminState
              error={result?.error}
              loading={!result ? 'Consultando métricas…' : undefined}
              empty="Ainda não há eventos medidos neste período. Os dados aparecem conforme o site registra atividade com consentimento de análise."
            />
          </AdminPanel>
        ))}
    </>
  );
}

interface AdminReview {
  id: number | string;
  listing_id: string;
  rating: number | string | null;
  body: string;
  status: string | null;
  created_at: string | null;
  stays_reservation_id?: string | null;
  source?: string;
}

const reviewLabels: Record<string, string> = {
  published: 'Publicada',
  pending: 'Em moderação',
  hidden: 'Oculta',
  'not-published': 'Não publicada',
};

export function AdminReviews({ canModerate, listing }: { canModerate: boolean; listing?: string }) {
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState('');
  const [search, setSearch] = useState('');
  const [imported, setImported] = useState(false);
  const [revision, setRevision] = useState(0);
  const [notice, setNotice] = useState('');
  const [active, setActive] = useState<number | string | null>(null);
  const result = useAdminQuery<AdminPage<AdminReview>>(
    queryPath(
      imported ? '/api/admin/stays-reviews' : '/api/admin/reviews',
      imported ? { page } : { page, status, q: search, listing },
    ),
    revision,
  );

  async function moderate(item: AdminReview, next: 'published' | 'hidden') {
    if (next === 'hidden' && !window.confirm('Ocultar esta avaliação do site?')) return;
    setActive(item.id);
    setNotice('');
    try {
      await adminWrite('/api/admin/reviews/' + item.id, 'PATCH', { status: next });
      setRevision((value) => value + 1);
    } catch (error) {
      setNotice(error instanceof Error ? error.message : 'Não foi possível moderar a avaliação.');
    } finally {
      setActive(null);
    }
  }

  function searchReviews(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const data = new FormData(event.currentTarget);
    setSearch(String(data.get('q') ?? '').trim());
    setStatus(String(data.get('status') ?? ''));
    setPage(1);
  }

  return (
    <>
      {!listing && (
        <>
          <AdminHeading
            title="Avaliações"
            detail="Comentários de hóspedes no Hospeda e avaliações consultadas na Stays."
          />
          <div className="flex flex-wrap gap-2" role="group" aria-label="Origem das avaliações">
            <Button
              variant={imported ? 'secondary' : 'primary'}
              aria-pressed={!imported}
              onClick={() => {
                setImported(false);
                setPage(1);
              }}
            >
              Hospeda
            </Button>
            <Button
              variant={imported ? 'primary' : 'secondary'}
              aria-pressed={imported}
              onClick={() => {
                setImported(true);
                setPage(1);
              }}
            >
              Stays e canais
            </Button>
          </div>
        </>
      )}
      <AdminPanel
        title={
          imported ? 'Avaliações Stays · últimos 90 dias' : 'Avaliações de estadias no Hospeda'
        }
      >
        {!imported && !listing && (
          <form onSubmit={searchReviews} className="flex flex-wrap items-end gap-3 p-4">
            <label className={labelClass}>
              Acomodação ou reserva
              <input name="q" defaultValue={search} maxLength={120} className={field} />
            </label>
            <label className={labelClass}>
              Situação
              <select name="status" defaultValue={status} className={field}>
                <option value="">Todas</option>
                {Object.entries(reviewLabels)
                  .filter(([key]) => key !== 'not-published')
                  .map(([key, value]) => (
                    <option key={key} value={key}>
                      {value}
                    </option>
                  ))}
              </select>
            </label>
            <Button type="submit" variant="secondary">
              Buscar
            </Button>
          </form>
        )}
        {notice && (
          <div className="p-4">
            <InlineNotice variant="error" role="alert">
              {notice}
            </InlineNotice>
          </div>
        )}
        {result?.data?.items.length ? (
          <ul className="divide-y divide-neutral-100">
            {result.data.items.map((item) => (
              <li className="grid gap-2 px-4 py-3 sm:px-5" key={item.id}>
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <strong className="text-sm">
                    {item.listing_id} · {item.source ?? 'Hospeda'} · Nota{' '}
                    {item.rating ?? 'indisponível'}
                    {imported ? ' na origem' : ' / 5'}
                  </strong>
                  {item.status && (
                    <StatusBadge>{reviewLabels[item.status] ?? item.status}</StatusBadge>
                  )}
                </div>
                <p className="whitespace-pre-wrap break-words text-sm text-neutral-800">
                  {item.body || 'Sem comentário na origem.'}
                </p>
                <p className="text-xs text-neutral-600">
                  {localDate(item.created_at)}
                  {item.stays_reservation_id ? ' · Reserva ' + item.stays_reservation_id : ''}
                </p>
                {!imported && canModerate && (
                  <div>
                    <Button
                      size="small"
                      variant="secondary"
                      loading={active === item.id}
                      disabled={active !== null && active !== item.id}
                      onClick={() =>
                        void moderate(item, item.status === 'published' ? 'hidden' : 'published')
                      }
                    >
                      {item.status === 'published' ? 'Ocultar avaliação' : 'Publicar avaliação'}
                    </Button>
                  </div>
                )}
              </li>
            ))}
          </ul>
        ) : (
          <AdminState
            error={result?.error}
            loading={!result ? 'Consultando avaliações…' : undefined}
          />
        )}
        {result?.data && <AdminPager page={page} more={result.data.hasMore} setPage={setPage} />}
      </AdminPanel>
    </>
  );
}
