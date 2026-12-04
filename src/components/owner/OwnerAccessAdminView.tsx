import React, { useEffect, useRef, useState } from 'react';
import { AlertCircle, RefreshCw, ShieldCheck } from 'lucide-react';
import { directBookingOperationsApi } from '../../services/directBookingOperationsApi';
import type {
  DirectBookingOperationsOrder,
  DirectBookingOperationsWebhook,
} from '../../services/directBookingOperationsApi';
import { ownerApi, type OwnerAccessRequest } from '../../services/ownerApi';
import { EmptyState } from '../EmptyState';
import { InlineNotice } from '../InlineNotice';
import { LoadingStatus } from '../LoadingStatus';
import { PagePagination } from '../PagePagination';
import { OwnerRequestCard } from './OwnerRequestCard';
import { DirectBookingOperationsCard, UnmatchedWebhookCard } from './DirectBookingOperationsCards';
import { OwnerAdminQueueSkeleton } from './OwnerPanelSkeletons';

interface OwnerAccessAdminViewProps {
  identityId: string;
  canManagePayments: boolean;
}

export const OwnerAccessAdminView: React.FC<OwnerAccessAdminViewProps> = ({
  identityId,
  canManagePayments,
}) => {
  const AccessRequestsHeading = canManagePayments ? 'h2' : 'h1';
  const dialogReturnFocusRef = useRef<HTMLElement>(null);
  const [requests, setRequests] = useState<OwnerAccessRequest[]>([]);
  const [operationsOrders, setOperationsOrders] = useState<DirectBookingOperationsOrder[]>([]);
  const [unmatchedWebhooks, setUnmatchedWebhooks] = useState<DirectBookingOperationsWebhook[]>([]);
  const [unmatchedWebhookTotal, setUnmatchedWebhookTotal] = useState(0);
  const [operationsLoading, setOperationsLoading] = useState(true);
  const [operationsError, setOperationsError] = useState('');
  const [operationsRefreshKey, setOperationsRefreshKey] = useState(0);
  const [operationsPage, setOperationsPage] = useState(1);
  const [operationsLastPage, setOperationsLastPage] = useState(1);
  const [operationsTotal, setOperationsTotal] = useState(0);
  const [webhookPage, setWebhookPage] = useState(1);
  const [webhookLastPage, setWebhookLastPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [refreshKey, setRefreshKey] = useState(0);
  const [operationsNotice, setOperationsNotice] = useState('');
  const [requestNotice, setRequestNotice] = useState('');

  useEffect(() => {
    let active = true;
    setLoading(true);
    setError('');
    void ownerApi
      .getOwnerAccessRequests()
      .then((items) => {
        if (active) setRequests(items);
      })
      .catch((loadError) => {
        if (active)
          setError(
            loadError instanceof Error
              ? loadError.message
              : 'Não foi possível carregar as solicitações.',
          );
      })
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
  }, [identityId, refreshKey]);

  useEffect(() => {
    if (!canManagePayments) {
      setOperationsLoading(false);
      return;
    }
    let active = true;
    setOperationsLoading(true);
    setOperationsError('');
    void directBookingOperationsApi
      .getDirectBookingOperationsOrders(operationsPage, webhookPage)
      .then((result) => {
        if (active) {
          setOperationsOrders(result.orders);
          setUnmatchedWebhooks(result.unmatchedWebhooks);
          setUnmatchedWebhookTotal(result.unmatchedWebhookTotal);
          setWebhookLastPage(result.unmatchedWebhookLastPage);
          setOperationsLastPage(result.lastPage);
          setOperationsTotal(result.total);
          if (result.currentPage > Math.max(result.lastPage, 1)) {
            setOperationsPage(Math.max(result.lastPage, 1));
          }
          if (result.unmatchedWebhookCurrentPage > result.unmatchedWebhookLastPage) {
            setWebhookPage(result.unmatchedWebhookLastPage);
          }
        }
      })
      .catch((loadError) => {
        if (active)
          setOperationsError(
            loadError instanceof Error
              ? loadError.message
              : 'Não foi possível carregar os pedidos em conferência.',
          );
      })
      .finally(() => {
        if (active) setOperationsLoading(false);
      });
    return () => {
      active = false;
    };
  }, [identityId, canManagePayments, operationsPage, webhookPage, operationsRefreshKey]);

  const handleActionStart = (): void => {
    setOperationsNotice('');
    setRequestNotice('');
  };
  const handleApproved = (message: string): void => {
    setRequestNotice(message);
    setRefreshKey((value) => value + 1);
  };
  const handleOperationUpdated = (message: string): void => {
    setOperationsNotice(message);
    setOperationsRefreshKey((value) => value + 1);
  };
  const handleWebhookRetried = (): void => {
    setOperationsNotice('Notificação enviada para uma nova tentativa de conciliação.');
    setOperationsRefreshKey((value) => value + 1);
  };

  return (
    <section
      ref={dialogReturnFocusRef}
      tabIndex={-1}
      className="mx-auto w-full max-w-5xl px-(--layout-page-gutter) py-8 outline-none focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
    >
      {canManagePayments && (
        <div className="mb-10">
          <div className="mb-5 flex flex-wrap items-start justify-between gap-3">
            <div>
              <div className="mb-2 inline-flex items-center gap-2 rounded-full border border-amber-200 bg-amber-50 px-3 py-1 text-xs font-bold text-amber-900">
                <AlertCircle className="h-4 w-4" aria-hidden="true" /> Operação de vendas diretas
              </div>
              <h1 className="text-page-title font-black tracking-tight text-neutral-950 sm:text-page-title-wide">
                Itens que precisam de ação
              </h1>
              <p className="mt-1 max-w-2xl text-sm text-neutral-600">
                Pedidos em conferência e notificações de pagamento sem tentativa local
                correspondente.
              </p>
            </div>
            <button
              type="button"
              onClick={() => {
                handleActionStart();
                setOperationsRefreshKey((value) => value + 1);
              }}
              disabled={operationsLoading}
              className="inline-flex min-h-11 items-center gap-2 rounded-xl border border-white/80 bg-white/75 px-4 py-2.5 text-sm font-bold text-neutral-700 shadow-sm backdrop-blur-xl hover:bg-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-600 disabled:opacity-60"
            >
              <RefreshCw
                className={`h-4 w-4 ${operationsLoading ? 'animate-spin' : ''}`}
                aria-hidden="true"
              />{' '}
              Atualizar fila
            </button>
          </div>
          {operationsNotice && (
            <InlineNotice variant="success" role="status" className="mb-4 font-semibold">
              {operationsNotice}
            </InlineNotice>
          )}
          {operationsError && (
            <InlineNotice variant="error" role="alert" className="mb-4 font-semibold">
              {operationsError}
            </InlineNotice>
          )}
          {operationsLoading ? (
            <div aria-busy="true" className="space-y-4">
              <LoadingStatus className="font-semibold">Carregando pedidos…</LoadingStatus>
              <OwnerAdminQueueSkeleton variant="operation" />
            </div>
          ) : !operationsError && operationsOrders.length === 0 && unmatchedWebhookTotal === 0 ? (
            <div className="rounded-3xl border border-emerald-200 bg-emerald-50/70 p-8 text-center text-sm font-semibold text-emerald-900">
              Nenhum pedido exige ação operacional agora.
            </div>
          ) : (
            <>
              {!operationsError && unmatchedWebhookTotal > 0 && unmatchedWebhooks.length === 0 && (
                <p role="alert">
                  Há {unmatchedWebhookTotal} notificação(ões) pendente(s) sem detalhes disponíveis.
                  Atualize a fila para tentar novamente.
                </p>
              )}
              {unmatchedWebhooks.length > 0 && (
                <section aria-labelledby="unmatched-webhooks-title" className="mb-6 space-y-3">
                  <div>
                    <h2
                      id="unmatched-webhooks-title"
                      className="text-base font-extrabold text-neutral-900"
                    >
                      Notificações sem pedido vinculado
                    </h2>
                    <p className="mt-1 text-xs text-neutral-600">
                      {unmatchedWebhookTotal} notificação(ões) aguardam associação ou conferência.
                      {unmatchedWebhookTotal > 0 &&
                        ` · página ${webhookPage} de ${Math.max(webhookLastPage, 1)}`}
                    </p>
                  </div>
                  <div className="space-y-3">
                    {unmatchedWebhooks.map((webhook) => (
                      <UnmatchedWebhookCard
                        key={webhook.id}
                        webhook={webhook}
                        onActionStart={handleActionStart}
                        onRetried={handleWebhookRetried}
                      />
                    ))}
                  </div>
                  <PagePagination
                    ariaLabel="Paginação das notificações sem pedido vinculado"
                    countLabel={`${unmatchedWebhookTotal} notificação(ões)`}
                    currentPage={webhookPage}
                    totalPages={webhookLastPage}
                    isBusy={operationsLoading}
                    onPageChange={setWebhookPage}
                  />
                </section>
              )}
              {operationsOrders.length > 0 && (
                <>
                  <h2 className="mb-3 text-base font-extrabold text-neutral-900">
                    Pedidos em conferência
                  </h2>
                  <div className="space-y-3">
                    {operationsOrders.map((order) => (
                      <DirectBookingOperationsCard
                        key={order.id}
                        order={order}
                        dialogReturnFocusRef={dialogReturnFocusRef}
                        onActionStart={handleActionStart}
                        onUpdated={handleOperationUpdated}
                      />
                    ))}
                  </div>
                  <PagePagination
                    ariaLabel="Paginação dos pedidos em conferência"
                    countLabel={`${operationsTotal} pedido(s)`}
                    currentPage={operationsPage}
                    totalPages={operationsLastPage}
                    isBusy={operationsLoading}
                    className="mt-4"
                    onPageChange={setOperationsPage}
                  />
                </>
              )}
            </>
          )}
        </div>
      )}

      <div className="border-t border-neutral-200 pt-8">
        <div className="mb-6 flex flex-wrap items-start justify-between gap-3">
          <div>
            <div className="mb-2 inline-flex items-center gap-2 rounded-full border border-orange-200 bg-orange-50/80 px-3 py-1 text-xs font-bold text-orange-800">
              <ShieldCheck className="h-4 w-4" /> Área restrita da Central
            </div>
            <AccessRequestsHeading className="text-page-title font-black tracking-tight text-neutral-950 sm:text-page-title-wide">
              Acessos de proprietários
            </AccessRequestsHeading>
            <p className="mt-1 max-w-2xl text-sm text-neutral-600">
              Confira a identidade por um canal oficial antes de associar uma conta do site ao
              cadastro da Stays. A pesquisa mostra apenas nome, identificador e quantidade de
              imóveis; a consulta considera os últimos 10 anos.
            </p>
          </div>
          <button
            type="button"
            onClick={() => {
              handleActionStart();
              setRefreshKey((value) => value + 1);
            }}
            disabled={loading}
            className="inline-flex min-h-11 items-center gap-2 rounded-xl border border-white/80 bg-white/75 px-4 py-2.5 text-sm font-bold text-neutral-700 shadow-sm backdrop-blur-xl hover:bg-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-600 disabled:opacity-60"
          >
            <RefreshCw className={`h-4 w-4 ${loading ? 'animate-spin' : ''}`} /> Atualizar
          </button>
        </div>

        {requestNotice && (
          <InlineNotice variant="success" role="status" className="mb-4 font-semibold">
            {requestNotice}
          </InlineNotice>
        )}
        {error && (
          <InlineNotice variant="error" role="alert" className="mb-4 font-semibold">
            {error}
          </InlineNotice>
        )}
        {loading ? (
          <div aria-busy="true" className="space-y-4">
            <LoadingStatus className="font-semibold">Carregando solicitações…</LoadingStatus>
            <OwnerAdminQueueSkeleton variant="access" count={3} />
          </div>
        ) : requests.length === 0 && !error ? (
          <div role="status">
            <EmptyState
              headingLevel={canManagePayments ? 'h3' : 'h2'}
              density="compact"
              title="Nenhuma solicitação pendente"
              description="As novas solicitações aparecerão aqui para conferência."
              className="border-white/80 bg-white/65 backdrop-blur-xl"
            />
          </div>
        ) : requests.length > 0 ? (
          <div className="space-y-4">
            {requests.map((request) => (
              <OwnerRequestCard
                key={request.userId}
                request={request}
                identityId={identityId}
                dialogReturnFocusRef={dialogReturnFocusRef}
                onActionStart={handleActionStart}
                onApproved={handleApproved}
              />
            ))}
          </div>
        ) : null}
      </div>
    </section>
  );
};
