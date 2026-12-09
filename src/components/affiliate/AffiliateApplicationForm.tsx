import { useState, type FormEvent } from 'react';
import { ClipboardList } from 'lucide-react';
import { apiFetch, ensureCsrfCookie } from '../../services/apiFetch';

export type AffiliateApplication = {
  profileType: 'individual' | 'company';
  companyName: string | null;
  promotionChannel: string | null;
  documentsCurrent: boolean;
};

const maxImageBytes = 2 * 1024 * 1024;
const imageAccept = '.jpg,.jpeg,.png,image/jpeg,image/png';

export function AffiliateApplicationForm({
  application,
  documentsRequired,
  applicantName,
  email,
  onSubmitted,
}: {
  application: AffiliateApplication | null;
  documentsRequired: boolean;
  applicantName: string;
  email: string;
  onSubmitted: () => Promise<void>;
}) {
  const [editing, setEditing] = useState(false);
  const [profileType, setProfileType] = useState(application?.profileType ?? 'individual');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const needsDocuments = documentsRequired && application && !application.documentsCurrent;

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (busy) return;
    const data = new FormData(event.currentTarget);
    for (const field of ['identityDocument', 'companyDocument']) {
      const file = data.get(field);
      if (file instanceof File && file.size > maxImageBytes) {
        setError('Cada imagem deve ter até 2 MB.');
        return;
      }
    }
    setError('');
    setBusy(true);
    try {
      await ensureCsrfCookie();
      const result = await apiFetch('/api/affiliate/application', {
        method: 'POST',
        headers: { Accept: 'application/json' },
        body: data,
      });
      if (!result.ok) {
        const payload = await result.json().catch(() => null);
        throw new Error(
          typeof payload?.message === 'string'
            ? payload.message
            : 'Não foi possível enviar o cadastro. Verifique os dados e tente novamente.',
        );
      }
      await onSubmitted();
      setEditing(false);
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : 'Não foi possível enviar o cadastro.');
    } finally {
      setBusy(false);
    }
  }

  return (
    <section className="affiliate-state-card affiliate-application">
      <span className="affiliate-state-icon">
        <ClipboardList size={21} aria-hidden="true" />
      </span>
      {application && !needsDocuments && !editing ? (
        <>
          <h2>Cadastro em análise</h2>
          <p>A Central recebeu seu cadastro. Acompanhe o status por aqui.</p>
          <dl>
            <div>
              <dt>Tipo de cadastro</dt>
              <dd>{application.profileType === 'company' ? 'Pessoa jurídica' : 'Pessoa física'}</dd>
            </div>
            {application.companyName && (
              <div>
                <dt>Razão social</dt>
                <dd>{application.companyName}</dd>
              </div>
            )}
            {application.promotionChannel && (
              <div>
                <dt>Canal de divulgação</dt>
                <dd>{application.promotionChannel}</dd>
              </div>
            )}
          </dl>
          <button type="button" className="affiliate-secondary" onClick={() => setEditing(true)}>
            Editar cadastro
          </button>
        </>
      ) : (
        <>
          <h2>{application ? 'Atualize seu cadastro' : 'Configure seu cadastro de afiliado'}</h2>
          <p>
            {needsDocuments
              ? 'Envie imagens atualizadas para que a Central possa analisar sua solicitação.'
              : 'Informe como você pretende participar do programa. Você pode acompanhar a análise aqui no portal.'}
          </p>
          <dl>
            <div>
              <dt>{profileType === 'company' ? 'Responsável pela conta' : 'Nome completo'}</dt>
              <dd>{applicantName}</dd>
            </div>
            <div>
              <dt>E-mail confirmado</dt>
              <dd>{email}</dd>
            </div>
          </dl>
          <form onSubmit={submit} className="affiliate-auth-form">
            <label>
              Tipo de cadastro
              <select
                name="profileType"
                value={profileType}
                onChange={(event) =>
                  setProfileType(event.target.value === 'company' ? 'company' : 'individual')
                }
                disabled={busy}
              >
                <option value="individual">Pessoa física</option>
                <option value="company">Pessoa jurídica</option>
              </select>
            </label>
            {profileType === 'company' && (
              <label>
                Razão social
                <input
                  name="companyName"
                  required
                  maxLength={160}
                  defaultValue={application?.companyName ?? ''}
                  disabled={busy}
                />
              </label>
            )}
            <label>
              Canal de divulgação (opcional)
              <input
                name="promotionChannel"
                maxLength={160}
                defaultValue={application?.promotionChannel ?? ''}
                placeholder="Ex.: Instagram, agência ou comunidade de viagem"
                disabled={busy}
              />
            </label>
            {documentsRequired && (
              <fieldset className="affiliate-application-documents" disabled={busy}>
                <legend>Documentos para análise</legend>
                <p id="affiliate-document-formats">
                  Use fotos nítidas em JPG ou PNG, até 2 MB por imagem. Consulte a{' '}
                  <a href="/privacidade">política de privacidade</a>.
                </p>
                <label>
                  {profileType === 'company'
                    ? 'Identificação com foto do responsável'
                    : 'Documento de identificação com foto'}
                  <input
                    name="identityDocument"
                    type="file"
                    accept={imageAccept}
                    required
                    aria-describedby="affiliate-document-formats"
                  />
                </label>
                {profileType === 'company' && (
                  <label>
                    Comprovante de inscrição no CNPJ
                    <input
                      name="companyDocument"
                      type="file"
                      accept={imageAccept}
                      required
                      aria-describedby="affiliate-document-formats"
                    />
                  </label>
                )}
              </fieldset>
            )}
            {error && <p role="alert">{error}</p>}
            <button type="submit" className="affiliate-primary" disabled={busy}>
              {busy ? 'Enviando cadastro…' : 'Enviar para análise'}
            </button>
            {editing && !needsDocuments && (
              <button
                type="button"
                className="affiliate-text-button"
                disabled={busy}
                onClick={() => {
                  setProfileType(application?.profileType ?? 'individual');
                  setEditing(false);
                  setError('');
                }}
              >
                Voltar ao cadastro
              </button>
            )}
          </form>
        </>
      )}
    </section>
  );
}
