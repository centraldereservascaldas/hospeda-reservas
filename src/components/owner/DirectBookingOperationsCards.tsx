import React, { useState, type RefObject } from 'react';
import { LoaderCircle, RefreshCw } from 'lucide-react';
import { directBookingOperationsApi } from '../../services/directBookingOperationsApi';
import type {
  DirectBookingOperationsOrder,
  DirectBookingOperationsWebhook,
} from '../../services/directBookingOperationsApi';
import { ConfirmationDialog } from '../ConfirmationDialog';
import { StatusBadge, type StatusBadgeTone } from '../StatusBadge';

type ConfirmationEmailStatus = NonNullable<
  DirectBookingOperationsOrder['confirmationEmail']
>['status'];

const confirmationEmailStatusLabels: Record<ConfirmationEmailStatus, string> = {
  pending: 'pendente',
  queued: 'na fila',
  processing: 'enviando',
  sent: 'enviado',
  failed: 'falhou',
  skipped: 'não enviado: reserva não está mais confirmada',
};

const orderStatusLabels: Record<DirectBookingOperationsOrder['status'], string> = {
  iniciado: 'Pedido iniciado',
  cotado: 'Cotação registrada',
  pre_reservado: 'Pré-reserva',
  liberacao_pendente: 'Liberação pendente',
  pagamento_pendente: 'Pagamento pendente',
  pago_em_confirmacao: 'Pago, aguardando Stays',
  entrada_conciliada: 'Entrada registrada',
  confirmado: 'Confirmado',
  concluido: 'Concluído',
  expirado: 'Expirado',
  pagamento_recusado: 'Pagamento recusado',
  atencao_operacional: 'Atenção operacional',
  cancelamento_solicitado: 'Cancelamento solicitado',
  reembolso_pendente: 'Reembolso pendente',
  reembolsado: 'Reembolsado',
  contestado: 'Contestado',
};

const operationsMoney = new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' });
const operationsDate = new Intl.DateTimeFormat('pt-BR', { dateStyle: 'medium' });
const operationsDateTime = new Intl.DateTimeFormat('pt-BR', {
  dateStyle: 'short',
  timeStyle: 'short',
});
const issueSourceLabels: Record<string, string> = {
  stays: 'Stays',
  payment: 'pagamento',
  payment_gateway: 'conciliação do gateway',
  webhook: 'notificação do gateway',
  email: 'e-mail transacional',
  late_or_unreserved_payment: 'pagamento após o prazo da pré-reserva',
  guest_cancellation_request: 'solicitação de cancelamento do hóspede',
};
const staysActionLabels: Record<string, string> = {
  create_client: 'Cadastro do hóspede',
  create_reservation: 'Criação da pré-reserva',
  cancel_reservation: 'Liberação da pré-reserva',
  register_payment: 'Lançamento do pagamento',
  confirm_reservation: 'Confirmação da reserva',
};
const manualCancellationReasonLabels: Record<string, string> = {
  guest_cancellation_requested: 'cancelamento solicitado pelo hóspede',
  payment_approved_after_hold: 'pagamento aprovado após o prazo da pré-reserva',
};
const webhookStatusLabels: Record<DirectBookingOperationsWebhook['status'], string> = {
  received: 'Recebido',
  retrying: 'Em nova tentativa',
  failed: 'Falha',
  queued: 'Na fila',
  processing: 'Em processamento',
};
const webhookStatusTones: Record<DirectBookingOperationsWebhook['status'], StatusBadgeTone> = {
  received: 'info',
  retrying: 'warning',
  failed: 'danger',
  queued: 'neutral',
  processing: 'info',
};

const getSuggestedNextAction = (order: DirectBookingOperationsOrder): string | null => {
  if (order.status === 'reembolso_pendente') {
    if (!order.staysCancellationConfirmed) {
      return order.staysReservationId
        ? 'Consulte a Stays para confirmar que a reserva foi cancelada.'
        : 'Localize a reserva correspondente na Stays e confirme o cancelamento antes de avançar.';
    }

    if (!order.gatewayRefundConfirmed) {
      return order.gatewayPaymentId
        ? 'Consulte o Mercado Pago para confirmar o estorno. A verificação não envia uma nova solicitação de reembolso.'
        : 'Localize a tentativa de pagamento correspondente no Mercado Pago e confirme o estorno; não solicite outro reembolso.';
    }

    return 'As duas conferências aparecem concluídas, mas o pedido permanece nesta fila. Atualize a fila e revise o histórico operacional.';
  }

  if (order.lastEvent?.code === 'payment_state_changed_during_reservation_release') {
    return 'A Stays confirmou o cancelamento da pré-reserva enquanto o pagamento mudava. Reconcilie o pagamento no gateway e trate a reserva com a equipe antes de informar o hóspede.';
  }

  if (
    order.status === 'atencao_operacional' &&
    order.latePaymentAfterHold &&
    order.paymentStatus === 'approved' &&
    order.staysReservationId !== null
  ) {
    return 'Verifique a disponibilidade e a reserva na Stays. Registre a revisão do pagamento tardio quando o pedido permitir; não confirme nem cancele automaticamente.';
  }

  if (order.existingDepositReviewRequired) {
    return 'Confira o pagamento e o lançamento da entrada na Stays antes de orientar o hóspede.';
  }

  if (order.paymentApprovedWithoutConfirmedReservation) {
    return 'Compare o pagamento aprovado no gateway com a reserva na Stays. Mantenha a confirmação ao hóspede suspensa até conciliar os dois registros.';
  }

  if (order.status === 'contestado') {
    return 'Confira o estado e os prazos da contestação no gateway e reconcilie a situação da reserva na Stays antes de responder ao hóspede.';
  }

  if (order.status === 'cancelamento_solicitado') {
    return 'Revise a política aplicável e a solicitação do hóspede. Registre o encaminhamento manual após decidir os próximos passos na Stays e no gateway.';
  }

  if (order.status === 'liberacao_pendente') {
    return 'Consulte o estado da reserva na Stays antes de repetir ou considerar concluída a liberação da pré-reserva.';
  }

  if (order.issue?.source === 'stays') {
    return 'Confira a ação e a mensagem da Stays e consulte o estado atual da reserva antes de qualquer repetição.';
  }

  if (order.issue?.source === 'payment' || order.issue?.source === 'webhook') {
    return 'Consulte o estado autoritativo do pagamento no gateway e reconcilie o pedido antes de iniciar outra tentativa.';
  }

  if (order.issue?.source === 'email') {
    return 'Confira o estado da outbox e a entrega do e-mail. Não recrie a reserva nem o pagamento para reenviar a comunicação.';
  }

  if (order.status === 'atencao_operacional') {
    return 'Revise o último evento e os registros de gateway e Stays para identificar a divergência antes de agir.';
  }

  return null;
};

export const DirectBookingOperationsCard: React.FC<{
  order: DirectBookingOperationsOrder;
  dialogReturnFocusRef: RefObject<HTMLElement | null>;
  onActionStart: () => void;
  onUpdated: (message: string) => void;
}> = ({ order, dialogReturnFocusRef, onActionStart, onUpdated }) => {
  const [confirmingManualCancellation, setConfirmingManualCancellation] = useState(false);
  const [confirmingResumeTokenRevocation, setConfirmingResumeTokenRevocation] = useState(false);
  const [startingManualCancellation, setStartingManualCancellation] = useState(false);
  const [manualCancellationError, setManualCancellationError] = useState('');
  const [verifyingStaysCancellation, setVerifyingStaysCancellation] = useState(false);
  const [staysCancellationError, setStaysCancellationError] = useState('');
  const [verifyingGatewayRefund, setVerifyingGatewayRefund] = useState(false);
  const [gatewayRefundError, setGatewayRefundError] = useState('');
  const [revokingResumeToken, setRevokingResumeToken] = useState(false);
  const [resumeTokenRevocationError, setResumeTokenRevocationError] = useState('');

  const startManualCancellation = async (): Promise<void> => {
    onActionStart();
    setStartingManualCancellation(true);
    setManualCancellationError('');
    try {
      await directBookingOperationsApi.startManualDirectBookingCancellation(order.publicReference);
      setConfirmingManualCancellation(false);
      onUpdated('Pedido encaminhado para cancelamento manual.');
    } catch (error) {
      setManualCancellationError(
        error instanceof Error ? error.message : 'Não foi possível encaminhar o pedido.',
      );
    } finally {
      setStartingManualCancellation(false);
    }
  };

  const verifyStaysCancellation = async (): Promise<void> => {
    onActionStart();
    setVerifyingStaysCancellation(true);
    setStaysCancellationError('');
    try {
      await directBookingOperationsApi.verifyManualDirectBookingStaysCancellation(
        order.publicReference,
      );
      onUpdated('Cancelamento confirmado na Stays.');
    } catch (error) {
      setStaysCancellationError(
        error instanceof Error
          ? error.message
          : 'Não foi possível confirmar o cancelamento na Stays.',
      );
    } finally {
      setVerifyingStaysCancellation(false);
    }
  };

  const verifyGatewayRefund = async (): Promise<void> => {
    onActionStart();
    setVerifyingGatewayRefund(true);
    setGatewayRefundError('');
    try {
      await directBookingOperationsApi.verifyManualDirectBookingGatewayRefund(
        order.publicReference,
      );
      onUpdated('Estorno confirmado no Mercado Pago.');
    } catch (error) {
      setGatewayRefundError(
        error instanceof Error
          ? error.message
          : 'Não foi possível confirmar o estorno no Mercado Pago.',
      );
    } finally {
      setVerifyingGatewayRefund(false);
    }
  };

  const revokeResumeToken = async (): Promise<void> => {
    onActionStart();
    setRevokingResumeToken(true);
    setResumeTokenRevocationError('');
    try {
      await directBookingOperationsApi.revokeDirectBookingResumeToken(order.publicReference);
      setConfirmingResumeTokenRevocation(false);
      onUpdated('Link de retomada revogado.');
    } catch (error) {
      setResumeTokenRevocationError(
        error instanceof Error
          ? error.message
          : 'Não foi possível revogar a credencial de retomada.',
      );
    } finally {
      setRevokingResumeToken(false);
    }
  };

  const latePaymentCancellationReview =
    order.status === 'atencao_operacional' &&
    order.latePaymentAfterHold &&
    order.paymentStatus === 'approved' &&
    order.staysReservationId !== null;
  const canStartManualCancellation =
    order.status === 'cancelamento_solicitado' || latePaymentCancellationReview;
  const suggestedNextAction = getSuggestedNextAction(order);
  const resumeTokenExpiresAt = order.resumeTokenExpiresAt
    ? Date.parse(order.resumeTokenExpiresAt)
    : Number.NaN;
  const hasValidResumeTokenExpiration = Number.isFinite(resumeTokenExpiresAt);
  const hasActiveResumeToken =
    order.hasResumeToken === true &&
    hasValidResumeTokenExpiration &&
    resumeTokenExpiresAt > Date.now();
  const hasExpiredResumeToken = hasValidResumeTokenExpiration && resumeTokenExpiresAt <= Date.now();
  const resumeTokenStatus =
    order.hasResumeToken === true
      ? !hasValidResumeTokenExpiration
        ? 'sem validade configurada'
        : hasActiveResumeToken
          ? 'ativa'
          : 'expirada'
      : order.resumeTokenRevocation
        ? 'revogada'
        : hasExpiredResumeToken
          ? 'expirada'
          : 'indisponível';

  return (
    <article className="rounded-2xl border border-amber-200/80 bg-white p-4 shadow-sm sm:p-5">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0">
          <div className="flex flex-wrap items-center gap-2">
            <h2 className="font-mono text-sm font-extrabold text-neutral-950">
              {order.publicReference.slice(0, 12).toUpperCase()}
            </h2>
            <span className="rounded-full border border-amber-200 bg-amber-50 px-2.5 py-1 text-[11px] font-bold text-amber-900">
              {orderStatusLabels[order.status]}
            </span>
          </div>
          <p className="mt-2 text-sm font-bold text-neutral-800">{order.guestName}</p>
          <p className="break-all text-xs text-neutral-600">{order.guestEmail}</p>
        </div>
        <p className="text-lg font-black text-neutral-950">
          {operationsMoney.format(Number(order.quoteTotal))}
        </p>
      </div>
      {(order.existingDepositReviewRequired ||
        order.paymentApprovedWithoutConfirmedReservation ||
        order.staysActionFailed) && (
        <ul
          className="mt-4 space-y-2 rounded-xl border border-rose-200 bg-rose-50 px-3 py-3 text-xs font-semibold text-rose-950"
          aria-label="Alertas operacionais prioritários"
        >
          {order.existingDepositReviewRequired && (
            <li role="alert">
              A entrada está em conferência. Verifique o pagamento e o lançamento na Stays.
            </li>
          )}
          {order.paymentApprovedWithoutConfirmedReservation && (
            <li role="alert">
              Pagamento aprovado sem reserva confirmada na Stays. Conferir antes de qualquer ação
              com o hóspede.
            </li>
          )}
          {order.staysActionFailed && (
            <li role="alert">Uma ação de integração com a Stays falhou e requer conferência.</li>
          )}
        </ul>
      )}
      {suggestedNextAction && (
        <p className="mt-3 rounded-xl border border-sky-200 bg-sky-50 px-3 py-3 text-xs leading-5 text-sky-950">
          <strong className="font-bold">Próximo passo sugerido:</strong> {suggestedNextAction}
        </p>
      )}
      {(order.hasResumeToken === true ||
        order.resumeTokenExpiresAt ||
        order.resumeTokenRevocation) && (
        <section
          className="mt-4 space-y-3 border-t border-neutral-100 pt-4"
          aria-label="Credencial de retomada do visitante"
        >
          <div className="text-xs leading-5 text-neutral-700">
            <p>
              Retomada como visitante:{' '}
              <strong className="font-semibold text-neutral-900">{resumeTokenStatus}</strong>
              {order.resumeTokenExpiresAt && hasValidResumeTokenExpiration && (
                <>
                  {hasExpiredResumeToken ? ' · expirou em ' : ' · válida até '}
                  {operationsDateTime.format(new Date(order.resumeTokenExpiresAt))}
                </>
              )}
            </p>
            {order.resumeTokenRevocation && (
              <p className="text-neutral-600">
                Revogada por ID{' '}
                <span className="break-all font-mono text-neutral-800">
                  {order.resumeTokenRevocation.reviewedBy ?? 'indisponível'}
                </span>
                {order.resumeTokenRevocation.at && (
                  <> · {operationsDateTime.format(new Date(order.resumeTokenRevocation.at))}</>
                )}
                .
              </p>
            )}
          </div>
          {resumeTokenRevocationError && !confirmingResumeTokenRevocation && (
            <p className="text-xs font-semibold text-rose-800" role="alert">
              {resumeTokenRevocationError}
            </p>
          )}
          {hasActiveResumeToken && (
            <div className="flex justify-end">
              <button
                type="button"
                onClick={() => {
                  setResumeTokenRevocationError('');
                  setConfirmingResumeTokenRevocation(true);
                }}
                disabled={revokingResumeToken}
                className="min-h-11 rounded-xl border border-rose-300 px-3 py-2 text-xs font-bold text-rose-800 hover:bg-rose-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700 disabled:cursor-wait disabled:opacity-50"
              >
                {revokingResumeToken ? 'Revogando link…' : 'Revogar link de visitante'}
              </button>
            </div>
          )}
        </section>
      )}
      <ConfirmationDialog
        isOpen={confirmingResumeTokenRevocation}
        title="Revogar link de visitante?"
        description="A revogação impede que este link retome o pedido como visitante. O titular ainda poderá acessá-lo depois de entrar com o e-mail confirmado correspondente. Esta ação não cancela a reserva nem o pagamento."
        confirmLabel="Revogar link"
        pendingLabel="Revogando link…"
        isPending={revokingResumeToken}
        error={resumeTokenRevocationError}
        returnFocusRef={dialogReturnFocusRef}
        onClose={() => {
          if (!revokingResumeToken) setConfirmingResumeTokenRevocation(false);
        }}
        onConfirm={() => void revokeResumeToken()}
      />
      <dl className="mt-4 grid gap-3 border-t border-neutral-200 pt-4 text-xs sm:grid-cols-2 lg:grid-cols-4">
        <div>
          <dt className="font-bold uppercase tracking-wide text-neutral-500">Imóvel</dt>
          <dd className="mt-1 font-semibold text-neutral-800">{order.listingId}</dd>
        </div>
        <div>
          <dt className="font-bold uppercase tracking-wide text-neutral-500">Estadia</dt>
          <dd className="mt-1 font-semibold text-neutral-800">
            {operationsDate.format(new Date(`${order.from}T12:00:00Z`))} –{' '}
            {operationsDate.format(new Date(`${order.to}T12:00:00Z`))}
          </dd>
        </div>
        <div>
          <dt className="font-bold uppercase tracking-wide text-neutral-500">Pagamento</dt>
          <dd className="mt-1 font-semibold text-neutral-800">
            {order.paymentStatus ?? 'Sem atualização'}
            {order.paymentMethod ? ` · ${order.paymentMethod}` : ''}
          </dd>
        </div>
        <div>
          <dt className="font-bold uppercase tracking-wide text-neutral-500">Stays</dt>
          <dd className="mt-1 break-all font-mono font-semibold text-neutral-800">
            {order.staysReservationId ?? 'Sem reserva vinculada'}
          </dd>
        </div>
      </dl>
      {(order.issue || order.gatewayPaymentId || order.confirmationEmail) && (
        <div className="mt-3 space-y-2 break-words border-t border-neutral-100 pt-3 text-[11px] text-neutral-500">
          {order.confirmationEmail && (
            <p>
              E-mail de confirmação:{' '}
              <strong className="font-semibold text-neutral-700">
                {confirmationEmailStatusLabels[order.confirmationEmail.status]}
              </strong>
              {' · '}
              {order.confirmationEmail.attempts} tentativa(s)
              {order.confirmationEmail.queuedAt &&
                ` · na fila desde ${operationsDateTime.format(new Date(order.confirmationEmail.queuedAt))}`}
              {order.confirmationEmail.nextAttemptAt &&
                ` · próxima tentativa ${operationsDateTime.format(new Date(order.confirmationEmail.nextAttemptAt))}`}
            </p>
          )}
          {order.issue && (
            <div>
              <p>
                Exceção ({issueSourceLabels[order.issue.source] ?? order.issue.source}
                {order.issue.action
                  ? ` · ${staysActionLabels[order.issue.action] ?? order.issue.action}`
                  : ''}
                ): <strong className="font-semibold text-neutral-700">{order.issue.status}</strong>
                {order.issue.code ? ` · ${order.issue.code}` : ''}
              </p>
              {order.issue.message && (
                <p className="mt-1 leading-5 text-neutral-600">{order.issue.message}</p>
              )}
            </div>
          )}
          {order.gatewayPaymentId && (
            <p className="break-all">
              ID do gateway: <span className="font-mono">{order.gatewayPaymentId}</span>
            </p>
          )}
        </div>
      )}
      {(order.createdAt || order.updatedAt || order.lastEvent) && (
        <p className="mt-3 break-words border-t border-neutral-100 pt-3 text-[11px] text-neutral-500 [overflow-wrap:anywhere]">
          {order.createdAt && (
            <span>Pedido criado {operationsDateTime.format(new Date(order.createdAt))}</span>
          )}
          {order.lastEvent?.event && (
            <span>
              {order.createdAt ? ' · ' : ''}Último evento:{' '}
              <strong className="font-semibold text-neutral-700">{order.lastEvent.event}</strong>
            </span>
          )}
          {order.lastEvent?.at && (
            <span>
              {order.lastEvent.event || order.createdAt ? ' · ' : ''}
              {operationsDateTime.format(new Date(order.lastEvent.at))}
            </span>
          )}
          {order.lastEvent?.previous_gateway_status && order.lastEvent.gateway_status && (
            <span>
              {' · '}Estado do gateway: {order.lastEvent.previous_gateway_status} →{' '}
              {order.lastEvent.gateway_status}
            </span>
          )}
          {order.updatedAt && (
            <span>
              {order.lastEvent?.at ? ' · ' : ''}Pedido atualizado{' '}
              {operationsDateTime.format(new Date(order.updatedAt))}
            </span>
          )}
        </p>
      )}
      {canStartManualCancellation && (
        <div className="mt-4 border-t border-neutral-100 pt-4">
          <div className="flex justify-end">
            <button
              type="button"
              onClick={() => {
                setManualCancellationError('');
                setConfirmingManualCancellation(true);
              }}
              className="min-h-11 rounded-xl border border-neutral-300 px-3 py-2 text-xs font-bold text-neutral-700 hover:bg-neutral-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
            >
              {latePaymentCancellationReview
                ? 'Registrar revisão de pagamento tardio'
                : 'Registrar encaminhamento manual'}
            </button>
          </div>
        </div>
      )}
      <ConfirmationDialog
        isOpen={confirmingManualCancellation}
        title={
          latePaymentCancellationReview
            ? 'Registrar revisão de pagamento tardio?'
            : 'Registrar encaminhamento manual?'
        }
        description={
          latePaymentCancellationReview
            ? 'O pagamento foi aprovado após o prazo da pré-reserva. Este registro inicia a revisão manual; não altera a Stays nem o Mercado Pago. A equipe ainda precisa cancelar a reserva na Stays e executar o estorno conforme a política aplicável.'
            : 'Este encaminhamento só registra a decisão e não altera a Stays nem o gateway. A equipe ainda precisará cancelar a reserva na Stays, executar o reembolso e conferir ambos.'
        }
        confirmLabel={
          latePaymentCancellationReview ? 'Registrar revisão' : 'Registrar encaminhamento'
        }
        pendingLabel="Registrando…"
        cancelLabel="Voltar"
        confirmVariant="primary"
        size="medium"
        isPending={startingManualCancellation}
        error={manualCancellationError}
        returnFocusRef={dialogReturnFocusRef}
        onClose={() => {
          if (!startingManualCancellation) setConfirmingManualCancellation(false);
        }}
        onConfirm={() => void startManualCancellation()}
      />
      {order.status === 'reembolso_pendente' && (
        <section
          className="mt-4 space-y-3 border-t border-neutral-100 pt-4"
          aria-label="Conferências de cancelamento"
        >
          <p className="text-xs leading-5 text-orange-950">
            O pedido só sai desta fila quando a Stays confirmar a baixa e o Mercado Pago informar o
            estorno.
          </p>
          {order.manualCancellationReview && (
            <p className="text-[11px] leading-5 text-neutral-600">
              Revisão registrada por ID{' '}
              <span className="font-mono text-neutral-800">
                {order.manualCancellationReview.reviewedBy ?? 'indisponível'}
              </span>
              {order.manualCancellationReview.reason
                ? ` · ${manualCancellationReasonLabels[order.manualCancellationReview.reason] ?? order.manualCancellationReview.reason}`
                : ''}
              {order.manualCancellationReview.at
                ? ` · ${operationsDateTime.format(new Date(order.manualCancellationReview.at))}`
                : ''}
              .
            </p>
          )}
          {order.manualGatewayRefundReview && (
            <p className="text-[11px] leading-5 text-neutral-600">
              Estorno conferido por ID{' '}
              <span className="font-mono text-neutral-800">
                {order.manualGatewayRefundReview.reviewedBy ?? 'indisponível'}
              </span>
              {order.manualGatewayRefundReview.at
                ? ` · ${operationsDateTime.format(new Date(order.manualGatewayRefundReview.at))}`
                : ''}
              .
            </p>
          )}
          <dl className="grid gap-2 text-xs sm:grid-cols-2">
            <div className="rounded-xl border border-neutral-200 bg-neutral-50 px-3 py-2">
              <dt className="font-bold text-neutral-600">Cancelamento na Stays</dt>
              <dd className="mt-1 font-semibold text-neutral-900">
                {order.staysCancellationConfirmed
                  ? 'Confirmado na consulta'
                  : 'Pendente de confirmação'}
              </dd>
            </div>
            <div className="rounded-xl border border-neutral-200 bg-neutral-50 px-3 py-2">
              <dt className="font-bold text-neutral-600">Estorno no gateway</dt>
              <dd className="mt-1 font-semibold text-neutral-900">
                {order.gatewayRefundConfirmed
                  ? 'Confirmado pelo Mercado Pago'
                  : 'Aguardando confirmação do Mercado Pago'}
              </dd>
            </div>
          </dl>
          {staysCancellationError && (
            <p className="text-xs font-semibold text-rose-800" role="alert">
              {staysCancellationError}
            </p>
          )}
          {gatewayRefundError && (
            <p className="text-xs font-semibold text-rose-800" role="alert">
              {gatewayRefundError}
            </p>
          )}
          {(!order.staysCancellationConfirmed || !order.gatewayRefundConfirmed) && (
            <div className="flex flex-wrap justify-end gap-2">
              {!order.gatewayRefundConfirmed && (
                <button
                  type="button"
                  onClick={() => void verifyGatewayRefund()}
                  disabled={verifyingGatewayRefund || !order.gatewayPaymentId}
                  className="min-h-11 rounded-xl border border-neutral-300 px-3 py-2 text-xs font-bold text-neutral-700 hover:bg-neutral-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700 disabled:cursor-wait disabled:opacity-50"
                >
                  {verifyingGatewayRefund
                    ? 'Consultando Mercado Pago…'
                    : 'Consultar estorno no Mercado Pago'}
                </button>
              )}
              {!order.staysCancellationConfirmed && (
                <button
                  type="button"
                  onClick={() => void verifyStaysCancellation()}
                  disabled={verifyingStaysCancellation || !order.staysReservationId}
                  className="min-h-11 rounded-xl border border-neutral-300 px-3 py-2 text-xs font-bold text-neutral-700 hover:bg-neutral-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700 disabled:cursor-wait disabled:opacity-50"
                >
                  {verifyingStaysCancellation
                    ? 'Consultando Stays…'
                    : 'Consultar cancelamento na Stays'}
                </button>
              )}
            </div>
          )}
        </section>
      )}
    </article>
  );
};

const getUnmatchedWebhookNextAction = (webhook: DirectBookingOperationsWebhook): string => {
  if (webhook.canRetry) {
    return 'Reprocesse esta notificação pelo botão abaixo. A conciliação consulta o pagamento no gateway e não cria outra cobrança.';
  }

  if (webhook.status === 'failed') {
    return 'O limite de novas conciliações foi atingido. Confira o pagamento diretamente no Mercado Pago e localize o pedido correspondente antes de qualquer ação.';
  }

  if (webhook.status === 'received') {
    return 'A notificação foi recebida e aguarda processamento. Não gere outra cobrança; confira o pagamento no Mercado Pago se ela continuar sem pedido vinculado.';
  }

  if (webhook.status === 'queued') {
    return 'A conciliação está na fila. Aguarde o processamento e não gere outra cobrança.';
  }

  if (webhook.status === 'retrying') {
    return 'O sistema tentará conciliar novamente. Aguarde a próxima tentativa e não gere outra cobrança.';
  }

  return 'A conciliação está processando esta notificação. Aguarde a atualização do pedido e não gere outra cobrança.';
};

export const UnmatchedWebhookCard: React.FC<{
  webhook: DirectBookingOperationsWebhook;
  onActionStart: () => void;
  onRetried: () => void;
}> = ({ webhook, onActionStart, onRetried }) => {
  const [isRetrying, setIsRetrying] = useState(false);
  const [retryError, setRetryError] = useState('');

  const retryWebhook = async (): Promise<void> => {
    onActionStart();
    setIsRetrying(true);
    setRetryError('');
    try {
      await directBookingOperationsApi.retryDirectBookingWebhook(webhook.id);
      onRetried();
    } catch (error) {
      setRetryError(
        error instanceof Error ? error.message : 'Não foi possível reenviar a notificação.',
      );
    } finally {
      setIsRetrying(false);
    }
  };

  return (
    <article className="rounded-2xl border border-amber-200/80 bg-white p-4 shadow-sm sm:p-5">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0">
          <h3 className="font-bold text-neutral-950">Notificação sem tentativa local</h3>
          <p className="mt-1 break-all font-mono text-xs text-neutral-600">
            ID do pagamento: {webhook.gatewayPaymentId}
          </p>
        </div>
        <StatusBadge tone={webhookStatusTones[webhook.status]} className="text-[11px]">
          {webhookStatusLabels[webhook.status]}
        </StatusBadge>
      </div>
      <dl className="mt-4 grid gap-3 border-t border-neutral-200 pt-4 text-xs sm:grid-cols-3">
        <div>
          <dt className="font-bold uppercase tracking-wide text-neutral-500">Conciliações</dt>
          <dd className="mt-1 font-semibold text-neutral-800">{webhook.attempts}</dd>
        </div>
        <div>
          <dt className="font-bold uppercase tracking-wide text-neutral-500">Último erro</dt>
          <dd className="mt-1 break-all font-mono font-semibold text-neutral-800">
            {webhook.errorCode ?? 'Sem código de erro'}
          </dd>
        </div>
        <div>
          <dt className="font-bold uppercase tracking-wide text-neutral-500">Atualizado</dt>
          <dd className="mt-1 font-semibold text-neutral-800">
            {webhook.updatedAt ? operationsDateTime.format(new Date(webhook.updatedAt)) : '—'}
          </dd>
        </div>
      </dl>
      <p className="mt-3 rounded-xl border border-sky-200 bg-sky-50 px-3 py-3 text-xs leading-5 text-sky-950">
        <strong className="font-bold">Próximo passo sugerido:</strong>{' '}
        {getUnmatchedWebhookNextAction(webhook)}
      </p>
      {retryError && (
        <p className="mt-3 text-sm font-semibold text-rose-800" role="alert">
          {retryError}
        </p>
      )}
      {webhook.canRetry && (
        <div className="mt-4 flex justify-end border-t border-neutral-100 pt-4">
          <button
            type="button"
            onClick={() => void retryWebhook()}
            disabled={isRetrying}
            className="inline-flex min-h-11 items-center gap-2 rounded-xl bg-neutral-950 px-4 py-2.5 text-sm font-bold text-white transition hover:bg-neutral-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700 disabled:cursor-wait disabled:opacity-60"
          >
            {isRetrying ? (
              <LoaderCircle className="h-4 w-4 motion-safe:animate-spin" aria-hidden="true" />
            ) : (
              <RefreshCw className="h-4 w-4" aria-hidden="true" />
            )}
            {isRetrying ? 'Enviando para conciliação…' : 'Tentar conciliação novamente'}
          </button>
        </div>
      )}
    </article>
  );
};
