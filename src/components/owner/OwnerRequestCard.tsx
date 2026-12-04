import React, { useEffect, useState, type RefObject } from 'react';
import { LoaderCircle, Search, ShieldCheck, UserRoundCheck } from 'lucide-react';
import { ownerApi, type OwnerAccessRequest, type StaysOwnerSummary } from '../../services/ownerApi';
import { CheckboxInput } from '../CheckboxInput';
import { RadioInput } from '../RadioInput';
import { ConfirmationDialog } from '../ConfirmationDialog';

export const OwnerRequestCard: React.FC<{
  request: OwnerAccessRequest;
  identityId: string;
  dialogReturnFocusRef: RefObject<HTMLElement | null>;
  onActionStart: () => void;
  onApproved: (message: string) => void;
}> = ({ request, identityId, dialogReturnFocusRef, onActionStart, onApproved }) => {
  const [query, setQuery] = useState('');
  const [owners, setOwners] = useState<StaysOwnerSummary[]>([]);
  const [selectedOwnerId, setSelectedOwnerId] = useState('');
  const [identityVerified, setIdentityVerified] = useState(false);
  const [searching, setSearching] = useState(false);
  const [saving, setSaving] = useState(false);
  const [confirmingRejection, setConfirmingRejection] = useState(false);
  const [rejectionError, setRejectionError] = useState('');
  const [error, setError] = useState('');

  useEffect(() => {
    let active = true;
    const term = query.trim();
    if (term.length < 2) {
      setOwners([]);
      setSearching(false);
      return () => {
        active = false;
      };
    }
    setSearching(true);
    const timer = window.setTimeout(() => {
      void ownerApi
        .searchStaysOwners(term)
        .then((results) => {
          if (active) setOwners(results);
        })
        .catch((searchError) => {
          if (active) {
            setOwners([]);
            setError(
              searchError instanceof Error ? searchError.message : 'A pesquisa na Stays falhou.',
            );
          }
        })
        .finally(() => {
          if (active) setSearching(false);
        });
    }, 300);
    return () => {
      active = false;
      window.clearTimeout(timer);
    };
  }, [identityId, query]);

  const handleApprove = async () => {
    if (!identityVerified || !selectedOwnerId) return;
    onActionStart();
    setSaving(true);
    setError('');
    try {
      await ownerApi.approveOwnerAccess(request.userId, selectedOwnerId);
      onApproved('Acesso de proprietário aprovado.');
    } catch (approveError) {
      setError(
        approveError instanceof Error ? approveError.message : 'Não foi possível aprovar o acesso.',
      );
    } finally {
      setSaving(false);
    }
  };

  const handleReject = async () => {
    onActionStart();
    setSaving(true);
    setRejectionError('');
    try {
      await ownerApi.rejectOwnerAccess(request.userId);
      setConfirmingRejection(false);
      onApproved('Solicitação de acesso recusada.');
    } catch (rejectError) {
      setRejectionError(
        rejectError instanceof Error ? rejectError.message : 'Não foi possível recusar o acesso.',
      );
    } finally {
      setSaving(false);
    }
  };

  const requestedAt = request.requestedAt
    ? new Intl.DateTimeFormat('pt-BR', { dateStyle: 'medium', timeStyle: 'short' }).format(
        new Date(request.requestedAt),
      )
    : 'Data indisponível';

  return (
    <article className="rounded-3xl border border-white/85 bg-white/70 p-5 shadow-[0_12px_36px_rgba(15,23,42,0.06)] backdrop-blur-xl sm:p-6">
      <div className="flex flex-wrap items-start justify-between gap-3 border-b border-neutral-200/70 pb-4">
        <div className="flex items-start gap-3">
          <span className="grid h-10 w-10 shrink-0 place-items-center rounded-2xl bg-orange-100 text-orange-700">
            <UserRoundCheck className="h-5 w-5" />
          </span>
          <div>
            <h2 className="font-extrabold text-neutral-900">
              {request.fullName || 'Nome não informado'}
            </h2>
            <p className="text-sm text-neutral-600">{request.email || 'E-mail não disponível'}</p>
            <p className="mt-1 text-xs text-neutral-400">Solicitado em {requestedAt}</p>
          </div>
        </div>
        <span className="rounded-full border border-amber-200 bg-amber-50 px-3 py-1 text-xs font-bold text-amber-800">
          Em análise
        </span>
      </div>

      <div className="mt-4">
        <label
          className="mb-2 block text-sm font-bold text-neutral-800"
          htmlFor={`stays-owner-search-${request.userId}`}
        >
          Localizar cadastro na Stays
        </label>
        <div className="relative">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-400" />
          <input
            id={`stays-owner-search-${request.userId}`}
            type="search"
            aria-describedby={`stays-owner-search-help-${request.userId}`}
            value={query}
            onChange={(event) => {
              setQuery(event.target.value);
              setOwners([]);
              setSelectedOwnerId('');
              setError('');
            }}
            placeholder="Pesquise pelo nome ou ID"
            className="min-h-11 w-full rounded-xl border border-neutral-200 bg-white/90 py-3 pl-10 pr-3 text-sm outline-none transition focus:border-orange-400 focus:ring-4 focus:ring-orange-100"
          />
        </div>
        <p
          id={`stays-owner-search-help-${request.userId}`}
          className="mt-1 text-xs text-neutral-500"
        >
          Digite pelo menos 2 caracteres do nome ou ID do cadastro na Stays.
        </p>
        {searching && (
          <p role="status" className="mt-2 flex items-center gap-2 text-xs text-neutral-500">
            <LoaderCircle className="h-3.5 w-3.5 animate-spin" /> Pesquisando na Stays…
          </p>
        )}
        {!searching && query.trim().length >= 2 && owners.length === 0 && !error && (
          <p role="status" className="mt-2 text-xs text-neutral-500">
            Nenhum cadastro corresponde à pesquisa.
          </p>
        )}
        {owners.length > 0 && (
          <fieldset
            aria-busy={searching}
            className="mt-2 max-h-48 space-y-1 overflow-y-auto rounded-xl border border-neutral-200 bg-white/90 p-1"
          >
            <legend className="sr-only">Cadastros correspondentes na Stays</legend>
            {owners.map((owner) => (
              <label
                key={owner.id}
                htmlFor={`stays-owner-match-${request.userId}-${owner.id}`}
                className={`flex min-h-11 w-full cursor-pointer items-center gap-3 rounded-lg px-3 py-2 text-left transition focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-orange-600 ${selectedOwnerId === owner.id ? 'bg-orange-50 ring-1 ring-orange-300' : 'hover:bg-neutral-50'}`}
              >
                <RadioInput
                  id={`stays-owner-match-${request.userId}-${owner.id}`}
                  name={`stays-owner-match-${request.userId}`}
                  value={owner.id}
                  checked={selectedOwnerId === owner.id}
                  onChange={() => setSelectedOwnerId(owner.id)}
                  className="h-5 w-5 shrink-0 accent-orange-600"
                />
                <span className="min-w-0 flex-1">
                  <span className="block truncate text-sm font-bold text-neutral-800">
                    {owner.name}
                  </span>
                  <span className="block truncate text-xs text-neutral-500">
                    ID {owner.id} ·{' '}
                    {owner.propertyCount === undefined
                      ? 'Quantidade de imóveis indisponível'
                      : `${owner.propertyCount} imóvel(is)`}
                  </span>
                </span>
              </label>
            ))}
          </fieldset>
        )}
      </div>

      <label
        htmlFor={`identity-verified-${request.userId}`}
        className="mt-4 flex min-h-11 cursor-pointer items-start gap-2.5 rounded-xl px-2 py-2 text-xs leading-relaxed text-neutral-700"
      >
        <CheckboxInput
          id={`identity-verified-${request.userId}`}
          size="large"
          checked={identityVerified}
          onChange={(event) => setIdentityVerified(event.target.checked)}
          className="mt-0.5"
        />
        <span>
          Confirmei a identidade do solicitante por um canal oficial da Central e verifiquei que ele
          corresponde a este proprietário.
        </span>
      </label>
      {error && (
        <p role="alert" className="mt-3 text-xs font-semibold text-red-700">
          {error}
        </p>
      )}
      <div className="mt-4 flex justify-end">
        <button
          type="button"
          onClick={() => {
            setRejectionError('');
            setConfirmingRejection(true);
          }}
          disabled={saving}
          className="mr-2 inline-flex min-h-11 items-center rounded-xl border border-red-200 bg-white px-4 py-2.5 text-sm font-bold text-red-700 transition hover:bg-red-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-red-700 disabled:opacity-45"
        >
          Recusar acesso
        </button>
        <button
          type="button"
          onClick={() => void handleApprove()}
          disabled={!identityVerified || !selectedOwnerId || saving}
          className="inline-flex min-h-11 items-center gap-2 rounded-xl bg-gradient-to-r from-orange-500 to-amber-500 px-4 py-2.5 text-sm font-extrabold text-white shadow-md shadow-orange-500/20 transition hover:brightness-105 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700 disabled:cursor-not-allowed disabled:opacity-45"
        >
          {saving ? (
            <LoaderCircle className="h-4 w-4 animate-spin" />
          ) : (
            <ShieldCheck className="h-4 w-4" />
          )}{' '}
          Aprovar acesso
        </button>
      </div>
      <ConfirmationDialog
        isOpen={confirmingRejection}
        title="Recusar acesso deste solicitante?"
        description={`A solicitação de ${request.fullName || request.email || 'este solicitante'} será recusada.`}
        confirmLabel="Recusar acesso"
        pendingLabel="Recusando acesso…"
        isPending={saving}
        error={rejectionError}
        returnFocusRef={dialogReturnFocusRef}
        onClose={() => {
          if (!saving) setConfirmingRejection(false);
        }}
        onConfirm={() => void handleReject()}
      />
    </article>
  );
};
