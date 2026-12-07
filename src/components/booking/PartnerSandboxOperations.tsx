import { useCallback, useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import { apiFetch } from '../../services/apiFetch';
import { useAccountSession } from '../../hooks/useAccountSession';

interface Order {
  id: string;
  supplier_property_id: string;
  check_in: string;
  check_out: string;
  guests: number;
  base_cents: number;
  payment_cents: number;
  payment_method: 'pix' | 'card';
  installments: number | null;
  supplier_payable_observed_cents: number | null;
  status: string;
  attention_reason: string | null;
  reservation_reference: string | null;
  supplier_operation_id: string | null;
}

const currency = (cents: number) =>
  (cents / 100).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });

function stayDate(value: string): string {
  const iso = value.slice(0, 10);
  const parts = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso);
  return parts ? `${parts[3]}/${parts[2]}/${parts[1]}` : iso;
}

function attentionMessage(order: Order): string {
  if (order.status === 'payment_verified')
    return 'Pagamento confirmado; aguardando o início da pré-reserva. Confira o processamento antes de qualquer ação.';
  if (order.status === 'reservation_starting')
    return 'Pagamento confirmado; pré-reserva em processamento. Confira o fornecedor antes de repetir.';
  switch (order.attention_reason) {
    case 'payment_outcome_unknown':
      return 'Resultado do pagamento ainda não confirmado. Consulte a Cielo antes de qualquer nova cobrança.';
    case 'payment_mismatch':
      return 'Dados do pagamento divergem do pedido. Confira a Cielo antes de continuar.';
    case 'payment_refund_review':
      return 'Há indício de devolução no pagamento. Confira o valor recebido na Cielo antes de continuar.';
    case 'supplier_outcome_unknown':
      return 'Pagamento confirmado; pré-reserva sem resultado confirmado. Confira a ImobSys e trate o pagamento com a equipe antes de repetir.';
    default:
      return 'Resultado pendente de análise. Confira o pagamento e a reserva antes de continuar.';
  }
}

/** Internal partner-order queue; the server independently enforces admin authorization. */
export function PartnerSandboxOperations() {
  const customerOperations = window.location.pathname === '/admin/partner-checkout';
  const operationsRoot = customerOperations
    ? '/api/owner/admin/partner-checkout/orders'
    : '/api/owner/admin/partner-sandbox/orders';
  const { accountSession } = useAccountSession({
    initialHash: window.location.hash,
    initialAuthCallbackError: '',
  });
  const token = accountSession?.user.id;
  const [orders, setOrders] = useState<Order[]>([]);
  const [message, setMessage] = useState('');
  const [busy, setBusy] = useState(false);
  const [page, setPage] = useState(1);
  const [nextPage, setNextPage] = useState<number | null>(null);
  const [supplierStatus, setSupplierStatus] = useState<Record<string, string>>({});
  const load = useCallback(
    async (requestedPage = 1) => {
      if (!token) return;
      try {
        const response = await apiFetch(`${operationsRoot}?page=${requestedPage}`, {
          cache: 'no-store',
        });
        const result = await response.json();
        if (!response.ok || !Array.isArray(result.orders)) throw new Error();
        setOrders(result.orders);
        setPage(requestedPage);
        setNextPage(typeof result.nextPage === 'number' ? result.nextPage : null);
        setMessage('');
      } catch {
        setMessage('Não foi possível carregar os pedidos. Confira o acesso da conta.');
      }
    },
    [token, operationsRoot],
  );
  useEffect(() => {
    void load();
  }, [load]);

  async function record(event: FormEvent<HTMLFormElement>, order: Order) {
    event.preventDefault();
    if (!token || busy) return;
    const form = event.currentTarget;
    const data = new FormData(form);
    const amount = Number(String(data.get('amount')).replace(',', '.'));
    if (!Number.isFinite(amount) || amount <= 0) {
      setMessage('Informe um valor válido.');
      return;
    }
    if (typeof order.supplier_payable_observed_cents !== 'number') {
      setMessage(
        'O valor do fornecedor não está disponível para conferência. Mantenha o pedido na fila.',
      );
      return;
    }
    if (Math.round(amount * 100) !== order.supplier_payable_observed_cents) {
      setMessage(
        'O valor informado é diferente do valor observado. Confira o pagamento antes de concluir.',
      );
      return;
    }
    setBusy(true);
    try {
      const response = await apiFetch(
        `${operationsRoot}/${encodeURIComponent(order.id)}/manual-payment`,
        {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            amountCents: Math.round(amount * 100),
            reference: String(data.get('reference') || ''),
          }),
        },
      );
      if (!response.ok) throw new Error();
      await load();
      setMessage(
        customerOperations
          ? 'Pagamento ao fornecedor registrado.'
          : 'Pagamento ao fornecedor registrado no teste.',
      );
    } catch {
      setMessage(
        'Não foi possível registrar. Atualize a fila e confira o pedido antes de tentar novamente.',
      );
    } finally {
      setBusy(false);
    }
  }

  async function consultSupplier(order: Order) {
    if (!token || busy) return;
    setBusy(true);
    try {
      const response = await apiFetch(
        `${operationsRoot}/${encodeURIComponent(order.id)}/supplier-status`,
        {
          cache: 'no-store',
        },
      );
      const result: unknown = await response.json();
      if (
        !response.ok ||
        !result ||
        typeof result !== 'object' ||
        !('state' in result) ||
        typeof result.state !== 'string'
      )
        throw new Error();
      const status =
        'partnerStatus' in result && typeof result.partnerStatus === 'string'
          ? result.partnerStatus
          : 'unknown';
      const ref =
        'reservationReference' in result && typeof result.reservationReference === 'string'
          ? result.reservationReference
          : 'não identificada';
      const stateLabel: Record<string, string> = {
        starting: 'em processamento',
        created: 'registrada',
        unknown: 'incerta',
        rejected: 'recusada',
      };
      const partnerLabel: Record<string, string> = {
        confirmed: 'confirmada',
        cancelled: 'cancelada',
        unknown: 'não identificada',
      };
      const state = result.state;
      const identity =
        'propertyIdentityMatch' in result && result.propertyIdentityMatch === true
          ? 'O link do imóvel coincide.'
          : 'propertyIdentityMatch' in result && result.propertyIdentityMatch === false
            ? 'O link do imóvel diverge; não confirme este pedido.'
            : 'A identidade do imóvel não foi observada.';
      const dates =
        'stayDatesMatch' in result && result.stayDatesMatch === true
          ? 'As datas observadas coincidem.'
          : 'stayDatesMatch' in result && result.stayDatesMatch === false
            ? 'As datas divergem; não confirme este pedido.'
            : 'As datas não foram observadas.';
      setSupplierStatus((current) => ({
        ...current,
        [order.id]: `Operação: ${stateLabel[state] ?? 'desconhecida'}; situação no fornecedor: ${partnerLabel[status] ?? 'não identificada'}; referência: ${ref}. ${identity} ${dates} Confira os demais dados na ImobSys.`,
      }));
    } catch {
      setSupplierStatus((current) => ({
        ...current,
        [order.id]: 'Consulta indisponível. Mantenha a conferência manual e não repita a reserva.',
      }));
    } finally {
      setBusy(false);
    }
  }

  async function reviewReservation(event: FormEvent<HTMLFormElement>, order: Order) {
    event.preventDefault();
    if (!token || busy) return;
    const data = new FormData(event.currentTarget);
    const value = Number(String(data.get('baseAmount')).replace(',', '.'));
    if (!Number.isFinite(value) || value <= 0) {
      setMessage('Informe o valor da reserva observado na ImobSys.');
      return;
    }
    setBusy(true);
    try {
      const response = await apiFetch(
        `${operationsRoot}/${encodeURIComponent(order.id)}/supplier-review`,
        {
          method: 'POST',
          headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' },
          body: JSON.stringify({
            reference: String(data.get('reference') || ''),
            propertyId: String(data.get('propertyId') || ''),
            from: String(data.get('from') || ''),
            to: String(data.get('to') || ''),
            guests: Number(data.get('guests')),
            baseCents: Math.round(value * 100),
            confirmed: data.get('confirmed') === 'on',
          }),
        },
      );
      if (!response.ok) throw new Error();
      await load(page);
      setMessage('Conferência registrada. O pedido aguarda pagamento manual ao fornecedor.');
    } catch {
      setMessage('Os dados não conferem ou o pedido mudou. Confira novamente na ImobSys.');
    } finally {
      setBusy(false);
    }
  }

  return (
    <main className="mx-auto max-w-4xl p-6 text-slate-900">
      <h1 className="text-2xl font-bold">
        {customerOperations ? 'Pedidos de parceiros' : 'Pedidos de parceiros — teste'}
      </h1>
      <p className="mt-2 text-sm">
        {customerOperations
          ? 'Acompanhe os pagamentos confirmados e registre o pagamento manual ao fornecedor.'
          : 'Fila interna de sandbox. Nenhum pagamento é feito nesta tela.'}
      </p>
      {!token ? (
        <p className="mt-6">Entre com uma conta administradora no site para consultar a fila.</p>
      ) : (
        <>
          <button
            type="button"
            onClick={() => void load()}
            className="my-5 rounded-xl border px-4 py-2"
          >
            Atualizar fila
          </button>
          {orders.length === 0 && !message && <p>Nenhum pedido aguardando atendimento.</p>}
          <div className="grid gap-4">
            {orders.map((order) => (
              <article key={order.id} className="rounded-2xl border bg-white p-5 shadow-sm">
                <h2 className="font-bold">Imóvel {order.supplier_property_id}</h2>
                <p>
                  {stayDate(order.check_in)} até {stayDate(order.check_out)} · {order.guests}{' '}
                  hóspedes
                </p>
                <p>Valor da hospedagem: {currency(order.base_cents)}</p>
                <p>
                  Valor previsto do hóspede: {currency(order.payment_cents)} ·{' '}
                  {order.payment_method === 'pix'
                    ? 'Pix'
                    : `cartão${order.installments ? ` em ${order.installments}x` : ''}`}
                </p>
                {order.attention_reason === 'supplier_outcome_unknown' && (
                  <div>
                    {order.reservation_reference && (
                      <p>Referência recebida para conferência: {order.reservation_reference}</p>
                    )}
                    {order.supplier_operation_id && (
                      <p>Identificador de conferência: {order.supplier_operation_id}</p>
                    )}
                    <button
                      type="button"
                      disabled={busy}
                      onClick={() => void consultSupplier(order)}
                      className="mt-2 rounded-xl border px-4 py-2"
                    >
                      Consultar operação
                    </button>
                    {supplierStatus[order.id] && <p role="status">{supplierStatus[order.id]}</p>}
                    <details className="mt-3">
                      <summary className="cursor-pointer font-semibold">
                        Registrar conferência manual
                      </summary>
                      <p className="mt-2 text-sm">
                        Consulte a ImobSys e digite os dados observados. Não crie outra pré-reserva.
                      </p>
                      <form
                        onSubmit={(event) => void reviewReservation(event, order)}
                        className="mt-3 grid gap-2 sm:grid-cols-2"
                      >
                        <label>
                          Referência da pré-reserva
                          <input
                            required
                            name="reference"
                            inputMode="numeric"
                            pattern="[1-9][0-9]{0,11}"
                            className="block w-full rounded border p-2"
                          />
                        </label>
                        <label>
                          Código do imóvel
                          <input
                            required
                            name="propertyId"
                            className="block w-full rounded border p-2"
                          />
                        </label>
                        <label>
                          Entrada
                          <input
                            required
                            name="from"
                            type="date"
                            className="block w-full rounded border p-2"
                          />
                        </label>
                        <label>
                          Saída
                          <input
                            required
                            name="to"
                            type="date"
                            className="block w-full rounded border p-2"
                          />
                        </label>
                        <label>
                          Hóspedes
                          <input
                            required
                            name="guests"
                            type="number"
                            min="1"
                            className="block w-full rounded border p-2"
                          />
                        </label>
                        <label>
                          Valor da hospedagem (R$)
                          <input
                            required
                            name="baseAmount"
                            inputMode="decimal"
                            className="block w-full rounded border p-2"
                          />
                        </label>
                        <label className="sm:col-span-2">
                          <input required name="confirmed" type="checkbox" /> Confirmei na ImobSys
                          que a pré-reserva está ativa e os dados acima correspondem ao pedido.
                        </label>
                        <button
                          disabled={busy}
                          className="rounded bg-orange-700 p-2 font-bold text-white"
                        >
                          Registrar conferência
                        </button>
                      </form>
                    </details>
                  </div>
                )}
                {order.status === 'awaiting_seller_payment' ? (
                  <>
                    <p>
                      Pré-reserva: {order.reservation_reference} · aguardando pagamento ao
                      fornecedor
                    </p>
                    <p>
                      Valor observado para pagar:{' '}
                      {typeof order.supplier_payable_observed_cents === 'number'
                        ? currency(order.supplier_payable_observed_cents)
                        : 'não informado'}
                      . Confirme na ImobSys.
                    </p>
                    <form
                      onSubmit={(event) => void record(event, order)}
                      className="mt-4 grid gap-2 sm:grid-cols-3"
                    >
                      <label>
                        Valor pago (R$)
                        <input
                          name="amount"
                          inputMode="decimal"
                          required
                          className="block w-full rounded border p-2"
                        />
                      </label>
                      <label>
                        Referência do pagamento
                        <input
                          name="reference"
                          maxLength={100}
                          required
                          className="block w-full rounded border p-2"
                        />
                      </label>
                      <button
                        disabled={busy}
                        className="self-end rounded bg-orange-700 p-2 font-bold text-white"
                      >
                        Registrar pagamento
                      </button>
                    </form>
                  </>
                ) : (
                  <p className="font-semibold text-amber-800">
                    Precisa de conferência: {attentionMessage(order)}
                  </p>
                )}
              </article>
            ))}
          </div>
          {(page > 1 || nextPage !== null) && (
            <div className="mt-5 flex items-center gap-4">
              <button
                type="button"
                disabled={page <= 1}
                onClick={() => void load(page - 1)}
                className="rounded-xl border px-4 py-2 disabled:opacity-50"
              >
                Anterior
              </button>
              <span>Página {page}</span>
              <button
                type="button"
                disabled={nextPage === null}
                onClick={() => nextPage !== null && void load(nextPage)}
                className="rounded-xl border px-4 py-2 disabled:opacity-50"
              >
                Próxima
              </button>
            </div>
          )}
        </>
      )}
      <p role="status" className="mt-4">
        {message}
      </p>
    </main>
  );
}
