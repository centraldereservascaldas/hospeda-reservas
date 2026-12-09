import { useState, type FormEvent } from 'react';
import { Button } from '../Button';
import { StatusBadge } from '../StatusBadge';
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
import { currency, localDate, queryPath, useAdminQuery, type AdminPage } from './adminData';

type Attribution = {
  kind: 'campaign' | 'organic' | 'unknown';
  campaign: string | null;
  medium: string | null;
  source: string | null;
};

interface Transaction {
  id: string;
  provider: string | null;
  method: string | null;
  status: string;
  amount: string;
  currency: string;
  gatewayPaymentId: string | null;
  gatewayOrderId: string | null;
  orderReference: string;
  reservationId: string | null;
  createdAt: string;
  paidAt: string | null;
  attribution: Attribution;
}

interface TransactionDetail extends Transaction {
  gatewayStatus: string | null;
  gatewayStatusDetail: string | null;
  baseAmount: string | null;
  checkoutSurcharge: string | null;
  reservationStatus: string | null;
  staysAccounting: string | null;
  settlement: string;
  affiliate: { id: number; full_name: string; nickname: string | null } | null;
}

interface ReservationSummary {
  id: string;
  public_reference: string;
  stays_reservation_id: string;
  listing_id: string;
  reservation_status: string | null;
  check_in: string;
  check_out: string;
  status: string;
  origin: string | null;
}

const paymentLabels: Record<string, string> = {
  approved: 'Aprovado',
  pending: 'Pendente',
  in_process: 'Em processamento',
  rejected: 'Recusado',
  cancelled: 'Cancelado',
  expired: 'Expirado',
  refunded: 'Estornado',
  charged_back: 'Contestado',
};
const attributionLabels = {
  campaign: 'Campanha identificada',
  organic: 'Orgânica identificada',
  unknown: 'Sem atribuição disponível',
};
const stayLabels: Record<string, string> = {
  booked: 'Confirmada',
  reserved: 'Pré-reserva',
  blocked: 'Bloqueada',
  canceled: 'Cancelada',
  cancelled: 'Cancelada',
};

function gateway(value: string | null) {
  if (value?.startsWith('mercadopago')) return 'Mercado Pago';
  if (value?.startsWith('cielo')) return 'Cielo';
  return value || 'Indisponível';
}

function PaymentStatus({ state }: { state: string }) {
  const tone =
    state === 'approved'
      ? 'success'
      : ['rejected', 'refunded', 'charged_back'].includes(state)
        ? 'danger'
        : 'neutral';
  return <StatusBadge tone={tone}>{paymentLabels[state] ?? state}</StatusBadge>;
}

function PaymentDetail({
  id,
  onBack,
  canViewReservations,
}: {
  id: string;
  onBack: () => void;
  canViewReservations: boolean;
}) {
  const result = useAdminQuery<{ item: TransactionDetail }>(
    '/api/admin/transactions/' + encodeURIComponent(id),
  );
  const item = result?.data?.item;
  return (
    <>
      <AdminHeading
        title="Detalhe da transação"
        detail="Pagamento, reserva e origem da venda."
        action={
          <Button variant="secondary" onClick={onBack}>
            Voltar ao extrato
          </Button>
        }
      />
      {item ? (
        <>
          <AdminPanel title={gateway(item.provider)} action={<PaymentStatus state={item.status} />}>
            <DetailFields
              fields={[
                ['ID no gateway', item.gatewayPaymentId],
                ['Pedido no gateway', item.gatewayOrderId],
                ['Valor da transação', currency(item.amount, item.currency)],
                ['Reserva na Stays', item.reservationId],
                ['Pedido Hospeda', item.orderReference],
                [
                  'Meio de pagamento',
                  item.method === 'pix' ? 'Pix' : item.method === 'card' ? 'Cartão' : item.method,
                ],
                ['Criado em', localDate(item.createdAt)],
                ['Pagamento confirmado em', localDate(item.paidAt)],
                ['Estado no gateway', item.gatewayStatusDetail ?? item.gatewayStatus],
                ['Valor base', currency(item.baseAmount, item.currency)],
                ['Acréscimo cobrado no checkout', currency(item.checkoutSurcharge, item.currency)],
              ]}
            />
          </AdminPanel>
          <AdminPanel
            title="Conciliação"
            action={
              canViewReservations &&
              item.reservationId && (
                <a
                  href={queryPath('/admin/reservas', { q: item.reservationId })}
                  className="rounded-full border border-neutral-300 px-4 py-2 text-sm font-bold"
                >
                  Abrir reserva
                </a>
              )
            }
          >
            <DetailFields
              fields={[
                [
                  'Reserva',
                  item.reservationStatus
                    ? (stayLabels[item.reservationStatus] ?? item.reservationStatus)
                    : null,
                ],
                [
                  'Baixa na Stays',
                  item.staysAccounting === 'succeeded'
                    ? 'Registrada'
                    : (item.staysAccounting ?? 'Sem evidência de baixa para esta tentativa'),
                ],
                ['Liquidado na conta', 'Sem relatório de liquidação vinculado'],
              ]}
            />
          </AdminPanel>
          <AdminPanel title="Origem comercial">
            <DetailFields
              fields={[
                ['Origem', attributionLabels[item.attribution.kind]],
                ['Campanha', item.attribution.campaign],
                [
                  'Fonte e mídia',
                  [item.attribution.source, item.attribution.medium].filter(Boolean).join(' / ') ||
                    null,
                ],
                ['Afiliado', item.affiliate?.full_name],
              ]}
            />
          </AdminPanel>
        </>
      ) : (
        <AdminPanel>
          <AdminState error={result?.error} loading="Consultando a transação…" />
        </AdminPanel>
      )}
    </>
  );
}

interface AccountMovement {
  SOURCE_ID?: string;
  EXTERNAL_REFERENCE?: string;
  TRANSACTION_TYPE: string;
  TRANSACTION_AMOUNT?: string;
  TRANSACTION_CURRENCY?: string;
  FEE_AMOUNT?: string;
  SETTLEMENT_NET_AMOUNT?: string;
  SETTLEMENT_CURRENCY?: string;
  SETTLEMENT_DATE?: string;
  TRANSACTION_DATE?: string;
  reservationId: string | null;
}

function AccountMovements() {
  const [page, setPage] = useState(1);
  const result = useAdminQuery<
    AdminPage<AccountMovement> & {
      state: string;
      report: { from: string | null; to: string | null; generatedAt: string | null } | null;
    }
  >(queryPath('/api/admin/account-movements', { page }));
  const data = result?.data;
  const status: Record<string, string> = {
    unconfigured: 'A conta do Mercado Pago ainda não está configurada.',
    empty: 'O Mercado Pago não retornou um extrato CSV já gerado para esta conta.',
    unavailable: 'Não foi possível consultar o extrato no Mercado Pago.',
    unsupported: 'O extrato disponível usa um formato incompatível com a consulta.',
  };
  return (
    <AdminPanel title="Movimentos da conta Mercado Pago">
      {data?.report && (
        <p className="p-4 text-sm text-neutral-600">
          Extrato de {localDate(data.report.from)} a {localDate(data.report.to)}.
        </p>
      )}
      {data?.items.length ? (
        <AdminTable
          columns={['Operação', 'Data', 'Referência', 'Reserva', 'Bruto', 'Tarifas', 'Líquido']}
        >
          {data.items.map((item, index) => (
            <tr key={index + ':' + (item.SOURCE_ID ?? '')}>
              <td>{item.TRANSACTION_TYPE}</td>
              <td>{localDate(item.SETTLEMENT_DATE ?? item.TRANSACTION_DATE)}</td>
              <td>{item.SOURCE_ID || item.EXTERNAL_REFERENCE || 'Sem referência'}</td>
              <td>{item.reservationId ?? 'Sem vínculo'}</td>
              <td>{currency(item.TRANSACTION_AMOUNT, item.TRANSACTION_CURRENCY)}</td>
              <td>{currency(item.FEE_AMOUNT, item.SETTLEMENT_CURRENCY)}</td>
              <td className="font-bold">
                {currency(item.SETTLEMENT_NET_AMOUNT, item.SETTLEMENT_CURRENCY)}
              </td>
            </tr>
          ))}
        </AdminTable>
      ) : (
        <AdminState
          error={result?.error}
          loading={!result ? 'Consultando extrato no Mercado Pago…' : undefined}
          empty={
            data ? (status[data.state] ?? 'Nenhum movimento encontrado neste extrato.') : undefined
          }
        />
      )}
      {data?.state === 'ready' && <AdminPager page={page} more={data.hasMore} setPage={setPage} />}
    </AdminPanel>
  );
}

export function AdminFinance({ canViewReservations }: { canViewReservations: boolean }) {
  const [view, setView] = useState<'transactions' | 'settlement'>('transactions');
  const [selection, setSelection] = useState('');
  const [filters, setFilters] = useState({
    q: '',
    provider: '',
    source: '',
    status: '',
    from: '',
    to: '',
  });
  const [page, setPage] = useState(1);
  const result = useAdminQuery<AdminPage<Transaction>>(
    selection || view === 'settlement'
      ? null
      : queryPath('/api/admin/transactions', { ...filters, page }),
  );
  const data = result?.data;

  function search(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const fields = new FormData(event.currentTarget);
    const value = (name: string) => String(fields.get(name) ?? '').trim();
    setFilters({
      q: value('q'),
      provider: value('provider'),
      source: value('source'),
      status: value('status'),
      from: value('from'),
      to: value('to'),
    });
    setPage(1);
  }

  if (selection)
    return (
      <PaymentDetail
        id={selection}
        onBack={() => setSelection('')}
        canViewReservations={canViewReservations}
      />
    );

  return (
    <>
      <AdminHeading
        title="Financeiro"
        detail="Tentativas de pagamento e rastreabilidade por reserva, origem e gateway."
      />
      <div className="flex flex-wrap gap-2" role="group" aria-label="Visões financeiras">
        <Button
          variant={view === 'transactions' ? 'primary' : 'secondary'}
          aria-pressed={view === 'transactions'}
          onClick={() => setView('transactions')}
        >
          Transações
        </Button>
        <Button
          variant={view === 'settlement' ? 'primary' : 'secondary'}
          aria-pressed={view === 'settlement'}
          onClick={() => setView('settlement')}
        >
          Movimentos da conta
        </Button>
      </div>
      {view === 'settlement' ? (
        <AccountMovements />
      ) : (
        <AdminPanel title="Extrato de transações">
          <form onSubmit={search} className="grid gap-3 p-4 sm:grid-cols-2 xl:grid-cols-4">
            <label className={labelClass}>
              Buscar
              <input
                defaultValue={filters.q}
                name="q"
                maxLength={120}
                placeholder="Reserva, código ou campanha"
                className={field}
              />
            </label>
            <label className={labelClass}>
              Gateway
              <select defaultValue={filters.provider} name="provider" className={field}>
                <option value="">Todos</option>
                <option value="mercadopago">Mercado Pago</option>
                <option value="cielo">Cielo</option>
              </select>
            </label>
            <label className={labelClass}>
              Origem
              <select defaultValue={filters.source} name="source" className={field}>
                <option value="">Todas</option>
                {Object.entries(attributionLabels).map(([key, value]) => (
                  <option value={key} key={key}>
                    {value}
                  </option>
                ))}
              </select>
            </label>
            <label className={labelClass}>
              Status
              <select defaultValue={filters.status} name="status" className={field}>
                <option value="">Todos</option>
                {Object.entries(paymentLabels).map(([key, value]) => (
                  <option value={key} key={key}>
                    {value}
                  </option>
                ))}
              </select>
            </label>
            <label className={labelClass}>
              De
              <input type="date" defaultValue={filters.from} name="from" className={field} />
            </label>
            <label className={labelClass}>
              Até
              <input type="date" defaultValue={filters.to} name="to" className={field} />
            </label>
            <div className="flex items-end">
              <Button type="submit">Aplicar filtros</Button>
            </div>
          </form>
          {data?.items.length ? (
            <AdminTable
              columns={['Gateway e ID', 'Reserva', 'Origem', 'Status', 'Valor', 'Detalhe']}
            >
              {data.items.map((row) => (
                <tr key={row.id}>
                  <td>
                    <strong>{gateway(row.provider)}</strong>
                    <span className="block break-all text-xs text-neutral-600">
                      {row.gatewayPaymentId ?? 'Sem código no gateway'}
                    </span>
                    <span className="block text-xs text-neutral-600">
                      {localDate(row.createdAt)}
                    </span>
                  </td>
                  <td>{row.reservationId ?? 'Sem vínculo'}</td>
                  <td>{row.attribution.campaign ?? attributionLabels[row.attribution.kind]}</td>
                  <td>
                    <PaymentStatus state={row.status} />
                  </td>
                  <td className="whitespace-nowrap font-bold">
                    {currency(row.amount, row.currency)}
                  </td>
                  <td>
                    <Button size="small" variant="secondary" onClick={() => setSelection(row.id)}>
                      Abrir
                    </Button>
                  </td>
                </tr>
              ))}
            </AdminTable>
          ) : (
            <AdminState
              error={result?.error}
              loading={!result ? 'Consultando as transações…' : undefined}
            />
          )}
          {data && <AdminPager page={page} more={data.hasMore} setPage={setPage} />}
        </AdminPanel>
      )}
    </>
  );
}

export function AdminReservations() {
  const [search, setSearch] = useState(
    () => new URLSearchParams(window.location.search).get('q') ?? '',
  );
  const [page, setPage] = useState(1);
  const result = useAdminQuery<AdminPage<ReservationSummary>>(
    queryPath('/api/admin/reservations', { q: search, page }),
  );
  return (
    <>
      <AdminHeading
        title="Reservas"
        detail="Pedidos do Hospeda vinculados à Stays. As reservas por acomodação estão em Propriedades."
      />
      <AdminPanel title="Reservas vinculadas">
        <form
          className="flex flex-wrap items-end gap-3 p-4"
          onSubmit={(event) => {
            event.preventDefault();
            setSearch(String(new FormData(event.currentTarget).get('q') ?? '').trim());
            setPage(1);
          }}
        >
          <label className={labelClass}>
            Buscar reserva
            <input
              name="q"
              defaultValue={search}
              maxLength={120}
              className={field}
              placeholder="Código da reserva ou acomodação"
            />
          </label>
          <Button type="submit">Buscar</Button>
        </form>
        {result?.data?.items.length ? (
          <AdminTable
            columns={[
              'Reserva Stays',
              'Acomodação',
              'Check-in',
              'Check-out',
              'Estado na Stays',
              'Origem',
            ]}
          >
            {result.data.items.map((row) => (
              <tr key={row.id}>
                <td className="font-bold">{row.stays_reservation_id}</td>
                <td>{row.listing_id}</td>
                <td>{localDate(row.check_in)}</td>
                <td>{localDate(row.check_out)}</td>
                <td>
                  {row.reservation_status
                    ? (stayLabels[row.reservation_status] ?? row.reservation_status)
                    : 'Indisponível'}
                </td>
                <td>
                  {row.origin === 'stays_existing'
                    ? 'Reserva existente'
                    : (row.origin ?? 'Indisponível')}
                </td>
              </tr>
            ))}
          </AdminTable>
        ) : (
          <AdminState
            error={result?.error}
            loading={!result ? 'Consultando reservas…' : undefined}
          />
        )}
        {result?.data && <AdminPager page={page} more={result.data.hasMore} setPage={setPage} />}
      </AdminPanel>
    </>
  );
}
