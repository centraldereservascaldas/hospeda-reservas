import { isValidCpf } from '../../utils/cpf';
import { useId } from 'react';
import { formatBrazilianDocument } from '../../utils/checkoutInputFormatting';

export function getPixPayerIdentification(
  value: string,
  allowAlphanumericCnpj = false,
): { type: 'CPF' | 'CNPJ'; number: string } | null {
  const number = allowAlphanumericCnpj
    ? value.replace(/[^a-z\d]/gi, '').toUpperCase()
    : value.replace(/\D/g, '');
  if (number.length === 11) return { type: 'CPF', number };
  if (number.length === 14 && (allowAlphanumericCnpj || /^\d{14}$/.test(number))) {
    return { type: 'CNPJ', number };
  }
  return null;
}

export function PixPayerIdentificationField({
  value,
  onChange,
  disabled = false,
  allowAlphanumericCnpj = false,
  holderCpf,
}: {
  holderCpf?: string;
  value: string;
  onChange: (value: string) => void;
  disabled?: boolean;
  allowAlphanumericCnpj?: boolean;
}) {
  const id = useId();
  return (
    <>
      <label htmlFor={id} className="mt-4 block text-sm font-medium text-neutral-900">
        CPF ou CNPJ de quem vai pagar o Pix
        <input
          id={id}
          name="pixPayerDocument"
          value={formatBrazilianDocument(value)}
          required
          disabled={disabled}
          inputMode={allowAlphanumericCnpj && /[a-z]/i.test(value) ? 'text' : 'numeric'}
          autoComplete="off"
          pattern={
            allowAlphanumericCnpj
              ? '(?:[0-9]{3}\\.[0-9]{3}\\.[0-9]{3}-[0-9]{2}|[A-Z0-9]{2}\\.[A-Z0-9]{3}\\.[A-Z0-9]{3}/[A-Z0-9]{4}-[0-9]{2})'
              : '(?:[0-9]{3}\\.[0-9]{3}\\.[0-9]{3}-[0-9]{2}|[0-9]{2}\\.[0-9]{3}\\.[0-9]{3}/[0-9]{4}-[0-9]{2})'
          }
          maxLength={18}
          title="Informe um CPF com 11 dígitos ou um CNPJ válido com 14 caracteres."
          onChange={(event) =>
            onChange(formatBrazilianDocument(event.target.value, allowAlphanumericCnpj))
          }
          className="mt-1.5 min-h-12 w-full rounded-xl border border-neutral-400/70 bg-white px-3 text-base outline-none focus-visible:border-orange-700 focus-visible:ring-2 focus-visible:ring-orange-700/20 disabled:bg-neutral-100"
        />
        <span className="mt-1 block text-xs font-normal text-neutral-600">
          Usado para identificar o pagador do Pix.
        </span>
      </label>
      {holderCpf !== undefined && (
        <label className="mt-2 flex min-h-11 cursor-pointer items-center gap-3 text-sm font-semibold text-neutral-800">
          <input
            type="checkbox"
            className="h-5 w-5 shrink-0 accent-orange-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-700"
            disabled={disabled || !isValidCpf(holderCpf.replace(/\D/g, ''))}
            checked={!!holderCpf && value.replace(/\D/g, '') === holderCpf.replace(/\D/g, '')}
            onChange={(event) =>
              onChange(event.target.checked ? formatBrazilianDocument(holderCpf) : '')
            }
          />
          Usar o mesmo CPF do titular
        </label>
      )}
    </>
  );
}
