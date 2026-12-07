import { useEffect, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { partnerSandboxCheckoutApi } from '../../services/partnerSandboxCheckoutApi';
import { LogoCRCN } from '../LogoCRCN';
import { loadCieloSopSdk } from '../../services/cieloSopSdk';
import {
  formatCardExpiration,
  formatCardNumber,
  isValidCardNumber,
} from '../../utils/checkoutInputFormatting';

function statusMessage(status: unknown): string {
  const customerFlow = window.location.pathname === '/checkout/imobsys';
  const test = customerFlow ? '' : ' de teste';
  switch (status) {
    case 'quoted':
      return `Pedido${test} criado; pagamento ainda não iniciado.`;
    case 'awaiting_payment':
      return 'Pré-reserva confirmada. Seus dados estão prontos para pagamento.';
    case 'payment_starting':
      return `Iniciando o pagamento${test}. Aguarde a conferência.`;
    case 'payment_pending':
      return `Aguardando confirmação do pagamento${test}.`;
    case 'payment_verified':
    case 'reservation_starting':
      return `Pagamento${test} confirmado; conferindo a pré-reserva.`;
    case 'awaiting_seller_payment':
      return 'Pré-reserva criada; aguardando pagamento manual à ImobSys pela equipe.';
    case 'payment_rejected':
      return `Pagamento${test} recusado.`;
    case 'quote_unavailable':
      return 'A cotação mudou ou não pôde ser consultada. Nenhum pagamento foi iniciado.';
    case 'payment_cancelled':
      return `Pagamento${test} cancelado.`;
    case 'attention_required':
      return 'Pedido precisa de conferência pela equipe antes de qualquer nova tentativa.';
    default:
      return 'Situação em conferência.';
  }
}

/** Partner checkout; PAN/CVV are tokenized directly by Cielo SOP in the browser. */
export function PartnerSandboxCheckout() {
  const params = new URLSearchParams(window.location.search);
  const customerFlow = window.location.pathname === '/checkout/imobsys';
  // Keep orders tied to the exact selected stay; never resume a different property or period.
  const storageKey = `partner-sandbox-reference:${JSON.stringify(
    ['propertyId', 'from', 'to', 'guests'].map((name) => params.get(name) ?? ''),
  )}`;
  const [reference, setReference] = useState(() => sessionStorage.getItem(storageKey) ?? '');
  const initialReference = useRef(reference);
  const [message, setMessage] = useState('');
  const [pix, setPix] = useState('');
  const [method, setMethod] = useState<'pix' | 'card'>('pix');
  const [busy, setBusy] = useState(false);
  const [orderStatus, setOrderStatus] = useState('');
  const [paymentCents, setPaymentCents] = useState<number | null>(null);
  const [installments, setInstallments] = useState<number | null>(null);
  const [availableMethods, setAvailableMethods] = useState<Array<'pix' | 'card'>>(['pix', 'card']);
  const [availabilityLoading, setAvailabilityLoading] = useState(customerFlow);
  const [checkoutUnavailable, setCheckoutUnavailable] = useState(false);
  const cardRef = useRef<HTMLDivElement>(null);
  useEffect(() => {
    if (!customerFlow) return;
    let active = true;
    void partnerSandboxCheckoutApi
      .availability()
      .then((result) => {
        const methods = Array.isArray(result.methods)
          ? result.methods.filter(
              (method): method is 'pix' | 'card' => method === 'pix' || method === 'card',
            )
          : [];
        if (!active) return;
        setAvailabilityLoading(false);
        setAvailableMethods(methods);
        setCheckoutUnavailable(result.enabled !== true || methods.length === 0);
        if (methods.length > 0) setMethod(methods[0]);
      })
      .catch(() => {
        if (active) {
          setAvailabilityLoading(false);
          setCheckoutUnavailable(true);
        }
      });
    return () => {
      active = false;
    };
  }, [customerFlow]);
  useEffect(() => {
    const savedReference = initialReference.current;
    if (!savedReference) return;
    let active = true;
    void partnerSandboxCheckoutApi
      .status(savedReference)
      .then((result) => {
        if (!active) return;
        setOrderStatus(typeof result.status === 'string' ? result.status : '');
        setMethod(result.method === 'card' ? 'card' : 'pix');
        setInstallments(typeof result.installments === 'number' ? result.installments : null);
        setPaymentCents(typeof result.paymentCents === 'number' ? result.paymentCents : null);
        setPix(typeof result.pix === 'string' ? result.pix : '');
        setMessage(statusMessage(result.status));
      })
      .catch(() => {
        if (active)
          setMessage(
            customerFlow
              ? 'Não foi possível recuperar seu pedido.'
              : 'Não foi possível recuperar o pedido de teste.',
          );
      });
    return () => {
      active = false;
    };
  }, [customerFlow]);
  useEffect(() => {
    if (
      !reference ||
      !['payment_pending', 'payment_verified', 'reservation_starting'].includes(orderStatus)
    )
      return;
    let active = true;
    let timer: number | undefined;
    let attempts = 0;
    const poll = async () => {
      try {
        if (orderStatus !== 'reservation_starting')
          await partnerSandboxCheckoutApi.reconcile(reference);
        const result = await partnerSandboxCheckoutApi.status(reference);
        if (!active) return;
        setOrderStatus(typeof result.status === 'string' ? result.status : '');
        setPix(typeof result.pix === 'string' ? result.pix : '');
        setMessage(statusMessage(result.status));
      } catch {
        if (active)
          setMessage(
            'Não foi possível atualizar. Consulte novamente antes de repetir o pagamento.',
          );
      }
      if (active && ++attempts < 60) timer = window.setTimeout(() => void poll(), 10000);
    };
    void poll();
    return () => {
      active = false;
      if (timer !== undefined) window.clearTimeout(timer);
    };
  }, [orderStatus, reference]);
  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const data = new FormData(event.currentTarget);
    setBusy(true);
    setMessage('');
    try {
      const submissionKey =
        sessionStorage.getItem(`${storageKey}:submission`) ?? crypto.randomUUID();
      sessionStorage.setItem(`${storageKey}:submission`, submissionKey);
      const order = await partnerSandboxCheckoutApi.create(
        {
          propertyId: String(data.get('propertyId')),
          from: String(data.get('from')),
          to: String(data.get('to')),
          guests: Number(data.get('guests')),
          acceptedBaseCents: Number(data.get('baseCents')),
          method,
          ...(method === 'card' ? { installments: Number(data.get('installments')) } : {}),
          customer: {
            fullName: String(data.get('fullName')),
            email: String(data.get('email')),
            cpf: String(data.get('cpf')),
            phone: String(data.get('phone')),
          },
        },
        submissionKey,
      );
      if (typeof order.reference !== 'string') throw new Error('Pedido precisa de conferência.');
      sessionStorage.setItem(storageKey, order.reference);
      setReference(order.reference);
      setOrderStatus(typeof order.status === 'string' ? order.status : '');
      setInstallments(method === 'card' ? Number(data.get('installments')) : null);
      setPaymentCents(typeof order.paymentCents === 'number' ? order.paymentCents : null);
      if (order.status === 'quoted') {
        setMessage(
          customerFlow
            ? 'Confira o valor antes de continuar para o pagamento.'
            : 'Confira o valor de teste antes de iniciar o pagamento.',
        );
      } else {
        const current = await partnerSandboxCheckoutApi.status(order.reference);
        setOrderStatus(typeof current.status === 'string' ? current.status : '');
        setPix(typeof current.pix === 'string' ? current.pix : '');
        setMessage(statusMessage(current.status));
      }
    } catch {
      const savedReference = sessionStorage.getItem(storageKey);
      if (savedReference) {
        try {
          const result = await partnerSandboxCheckoutApi.status(savedReference);
          setOrderStatus(typeof result.status === 'string' ? result.status : '');
          setMessage(statusMessage(result.status));
        } catch {
          setMessage('Não foi possível consultar o pedido. Confira antes de tentar novamente.');
        }
      } else {
        setMessage(
          customerFlow
            ? 'Não foi possível confirmar a reserva. Confira os dados e tente novamente.'
            : 'Não foi possível criar o pedido de teste. Confira os dados e a cotação.',
        );
      }
    } finally {
      setBusy(false);
    }
  }
  async function confirmPayment() {
    if (!reference || busy || paymentCents === null) return;
    setBusy(true);
    let paymentRequested = false;
    try {
      let paymentToken: string | undefined;
      if (method === 'card') {
        const card = cardRef.current?.querySelector<HTMLInputElement>('.bp-sop-cardnumber');
        const expiration = cardRef.current?.querySelector<HTMLInputElement>(
          '.bp-sop-cardexpirationdate',
        );
        const cvv = cardRef.current?.querySelector<HTMLInputElement>('.bp-sop-cardcvv');
        const holder = cardRef.current?.querySelector<HTMLInputElement>('.bp-sop-cardholdername');
        const digits = expiration?.value.replace(/\D/g, '') ?? '';
        if (
          !card ||
          !expiration ||
          !cvv ||
          !holder ||
          !isValidCardNumber(card.value.replace(/\D/g, '')) ||
          !/^(0[1-9]|1[0-2])\d{2}$/.test(digits) ||
          !/^\d{3,4}$/.test(cvv.value) ||
          holder.value.trim().length < 2
        ) {
          setMessage('Confira os dados do cartão de teste.');
          return;
        }
        const token = await partnerSandboxCheckoutApi.cardToken(reference);
        if (
          !['sandbox', 'production'].includes(String(token.environment)) ||
          typeof token.accessToken !== 'string' ||
          !token.accessToken
        )
          throw new Error('Token indisponível');
        await loadCieloSopSdk(token.environment === 'production' ? 'production' : 'sandbox');
        if (!window.bpSop_silentOrderPost) throw new Error('Cielo indisponível');
        const displayedCard = card.value;
        const displayedExpiration = expiration.value;
        card.value = displayedCard.replace(/\D/g, '');
        expiration.value = `${digits.slice(0, 2)}/20${digits.slice(2)}`;
        try {
          paymentToken = await new Promise<string>((resolve, reject) => {
            const timer = window.setTimeout(() => reject(new Error('Tempo esgotado')), 30000);
            window.bpSop_silentOrderPost!({
              accessToken: token.accessToken as string,
              environment: token.environment === 'production' ? 'production' : 'sandbox',
              language: 'pt',
              enableTokenize: false,
              onSuccess: (response) => {
                window.clearTimeout(timer);
                if (
                  typeof response.PaymentToken === 'string' &&
                  /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(
                    response.PaymentToken,
                  )
                )
                  resolve(response.PaymentToken);
                else reject(new Error('Token inválido'));
              },
              onError: () => {
                window.clearTimeout(timer);
                reject(new Error('Cartão recusado'));
              },
              onInvalid: () => {
                window.clearTimeout(timer);
                reject(new Error('Dados inválidos'));
              },
            });
          });
        } finally {
          card.value = displayedCard;
          expiration.value = displayedExpiration;
          cvv.value = '';
        }
      }
      paymentRequested = true;
      const payment = await partnerSandboxCheckoutApi.startPayment(reference, paymentToken);
      setPix(typeof payment.pix === 'string' ? payment.pix : '');
      setOrderStatus('payment_pending');
      setMessage(
        customerFlow
          ? 'Pagamento iniciado. A confirmação será atualizada nesta tela.'
          : 'Pagamento de teste iniciado. Consulte a situação abaixo.',
      );
    } catch {
      if (!paymentRequested) {
        const cvv = cardRef.current?.querySelector<HTMLInputElement>('.bp-sop-cardcvv');
        if (cvv) cvv.value = '';
        setMessage('Não foi possível validar o cartão de teste. Nenhum pagamento foi iniciado.');
        return;
      }
      try {
        const result = await partnerSandboxCheckoutApi.status(reference);
        setOrderStatus(typeof result.status === 'string' ? result.status : '');
        setMessage(statusMessage(result.status));
      } catch {
        setMessage('Não foi possível consultar o pedido. Confira antes de tentar novamente.');
      }
    } finally {
      setBusy(false);
    }
  }
  async function refresh() {
    setBusy(true);
    try {
      await partnerSandboxCheckoutApi.reconcile(reference);
      const result = await partnerSandboxCheckoutApi.status(reference);
      setOrderStatus(typeof result.status === 'string' ? result.status : '');
      setPix(typeof result.pix === 'string' ? result.pix : '');
      setMessage(statusMessage(result.status));
    } catch {
      setMessage('Não foi possível atualizar. Consulte novamente antes de repetir o pagamento.');
    } finally {
      setBusy(false);
    }
  }
  return (
    <main className="min-h-screen bg-[#f7f4ee] p-6 text-slate-900">
      <div className="mx-auto max-w-2xl rounded-3xl border border-white bg-white/90 p-6 shadow-xl">
        <LogoCRCN size="sm" variant="glass" />
        <h1 className="mt-6 text-2xl font-bold">
          {customerFlow ? 'Finalize sua reserva' : 'Checkout de teste'}
        </h1>
        <p className="mt-2 text-sm">
          {customerFlow
            ? 'Confira a hospedagem e escolha como pagar.'
            : 'Sandbox: use somente dados de teste.'}
        </p>
        {customerFlow && checkoutUnavailable && !reference && (
          <p
            role="status"
            className="mt-5 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm"
          >
            O checkout desta acomodação ainda não está disponível. Nenhuma cobrança foi iniciada.
          </p>
        )}
        {customerFlow && availabilityLoading && !reference && (
          <p
            role="status"
            className="mt-5 rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm"
          >
            Verificando as opções de pagamento…
          </p>
        )}
        {!reference && !(customerFlow && (availabilityLoading || checkoutUnavailable)) ? (
          <form onSubmit={submit} className="mt-6 grid gap-3">
            {customerFlow && (
              <section
                className="rounded-2xl border border-orange-200 bg-orange-50 p-4 text-sm"
                aria-label="Resumo da hospedagem"
              >
                <p className="font-bold">{params.get('title') || 'Imóvel selecionado'}</p>
                <p className="mt-1">
                  {params.get('from')?.split('-').reverse().join('/')} a{' '}
                  {params.get('to')?.split('-').reverse().join('/')} · {params.get('guests')}{' '}
                  hóspede(s)
                </p>
                <p className="mt-1 font-semibold">
                  Valor consultado:{' '}
                  {((Number(params.get('baseCents')) || 0) / 100).toLocaleString('pt-BR', {
                    style: 'currency',
                    currency: 'BRL',
                  })}
                </p>
              </section>
            )}
            {[
              ['propertyId', 'Imóvel'],
              ['from', 'Entrada'],
              ['to', 'Saída'],
              ['guests', 'Hóspedes'],
              ['baseCents', 'Valor em centavos'],
              ['fullName', 'Nome'],
              ['email', 'E-mail'],
              ['cpf', 'CPF'],
              ['phone', 'Telefone'],
            ].map(([name, label]) =>
              customerFlow && ['propertyId', 'from', 'to', 'guests', 'baseCents'].includes(name) ? (
                <input key={name} type="hidden" name={name} value={params.get(name) ?? ''} />
              ) : (
                <label key={name} className="grid gap-1 text-sm font-medium">
                  {label}
                  <input
                    className="rounded-xl border p-3"
                    name={name}
                    required
                    defaultValue={params.get(name) ?? ''}
                    type={
                      name === 'from' || name === 'to'
                        ? 'date'
                        : name === 'guests' || name === 'baseCents'
                          ? 'number'
                          : name === 'email'
                            ? 'email'
                            : 'text'
                    }
                    autoComplete={
                      name === 'email' ? 'email' : name === 'fullName' ? 'name' : undefined
                    }
                    min={name === 'guests' ? 1 : undefined}
                    max={name === 'guests' ? 10 : undefined}
                  />
                </label>
              ),
            )}
            <label>
              {customerFlow ? 'Como deseja pagar?' : 'Método'}{' '}
              <select
                value={method}
                onChange={(event) => setMethod(event.target.value as 'pix' | 'card')}
                className="rounded-xl border p-3"
              >
                {(!customerFlow || availableMethods.includes('pix')) && (
                  <option value="pix">Pix</option>
                )}
                {(!customerFlow || availableMethods.includes('card')) && (
                  <option value="card">
                    {customerFlow ? 'Cartão de crédito' : 'Cartão de teste'}
                  </option>
                )}
              </select>
            </label>
            {method === 'card' && (
              <>
                <label>
                  Parcelas{' '}
                  <input
                    name="installments"
                    type="number"
                    min="1"
                    max="6"
                    defaultValue="1"
                    required
                    className="rounded-xl border p-3"
                  />
                </label>
              </>
            )}
            <button disabled={busy} className="rounded-xl bg-orange-700 p-3 font-bold text-white">
              {customerFlow ? 'Criar pré-reserva e continuar' : 'Conferir valor'}
            </button>
          </form>
        ) : (
          <div className="mt-5 grid gap-3">
            {(orderStatus === 'quoted' || orderStatus === 'awaiting_payment') &&
              paymentCents !== null && (
                <>
                  {orderStatus === 'awaiting_payment' && (
                    <p className="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm">
                      Pré-reserva criada para estas datas. Continue o pagamento para concluir.
                    </p>
                  )}
                  <p>
                    Valor total do pagamento{customerFlow ? '' : ' de teste'}:{' '}
                    <strong>
                      {(paymentCents / 100).toLocaleString('pt-BR', {
                        style: 'currency',
                        currency: 'BRL',
                      })}
                    </strong>
                  </p>
                  {method === 'card' && installments !== null && installments > 1 && (
                    <p>
                      {installments} parcelas de até{' '}
                      {(Math.ceil(paymentCents / installments) / 100).toLocaleString('pt-BR', {
                        style: 'currency',
                        currency: 'BRL',
                      })}
                    </p>
                  )}
                  {method === 'card' && (
                    <div ref={cardRef} className="grid gap-3">
                      <label>
                        {customerFlow ? 'Número do cartão' : 'Número do cartão de teste'}
                        <input
                          autoComplete="cc-number"
                          inputMode="numeric"
                          onChange={(event) => {
                            event.currentTarget.value = formatCardNumber(event.currentTarget.value);
                          }}
                          className="bp-sop-cardnumber block w-full rounded-xl border p-3"
                        />
                      </label>
                      <label>
                        Validade
                        <input
                          autoComplete="cc-exp"
                          placeholder="MM/AA"
                          maxLength={5}
                          onChange={(event) => {
                            event.currentTarget.value = formatCardExpiration(
                              event.currentTarget.value,
                            );
                          }}
                          className="bp-sop-cardexpirationdate block w-full rounded-xl border p-3"
                        />
                      </label>
                      <label>
                        Código de segurança
                        <input
                          autoComplete="cc-csc"
                          inputMode="numeric"
                          maxLength={4}
                          className="bp-sop-cardcvv bp-sop-cardcvvc block w-full rounded-xl border p-3"
                        />
                      </label>
                      <label>
                        Nome no cartão
                        <input
                          autoComplete="cc-name"
                          className="bp-sop-cardholdername block w-full rounded-xl border p-3"
                        />
                      </label>
                    </div>
                  )}
                  <button
                    disabled={busy}
                    onClick={() => void confirmPayment()}
                    className="rounded-xl bg-orange-700 p-3 font-bold text-white"
                  >
                    {customerFlow
                      ? method === 'pix'
                        ? 'Gerar Pix'
                        : 'Pagar com cartão'
                      : 'Confirmar pagamento de teste'}
                  </button>
                </>
              )}
            {pix && (
              <textarea
                aria-label={customerFlow ? 'Pix para pagamento' : 'Pix de teste'}
                readOnly
                value={pix}
                className="rounded-xl border p-3"
              />
            )}
            <button
              disabled={busy}
              onClick={() => void refresh()}
              className="rounded-xl bg-orange-700 p-3 font-bold text-white"
            >
              Atualizar situação
            </button>
            {orderStatus === 'quote_unavailable' && (
              <button
                type="button"
                onClick={() => {
                  sessionStorage.removeItem(storageKey);
                  sessionStorage.removeItem(`${storageKey}:submission`);
                  window.location.assign('/');
                }}
                className="rounded-xl border border-neutral-300 p-3 font-bold"
              >
                Voltar à busca
              </button>
            )}
          </div>
        )}
        <p role="status" className="mt-4">
          {message}
        </p>
      </div>
    </main>
  );
}
