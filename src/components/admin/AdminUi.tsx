import type { ReactNode } from 'react';
import { Button } from '../Button';
import { InlineNotice } from '../InlineNotice';

export const field =
  'min-h-11 min-w-0 w-full rounded-xl border border-neutral-300 bg-white px-3 py-2 text-sm text-neutral-900';
export const labelClass = 'grid min-w-0 gap-1.5 text-sm font-semibold text-neutral-800';

export function AdminHeading({
  title,
  detail,
  action,
}: {
  title: string;
  detail: string;
  action?: ReactNode;
}) {
  return (
    <header className="flex flex-wrap items-end justify-between gap-4">
      <div>
        <h1 className="text-2xl font-extrabold tracking-tight text-neutral-950 sm:text-3xl">
          {title}
        </h1>
        <p className="mt-1 text-sm text-neutral-600">{detail}</p>
      </div>
      {action}
    </header>
  );
}

export function AdminPanel({
  title,
  action,
  children,
}: {
  title?: string;
  action?: ReactNode;
  children: ReactNode;
}) {
  return (
    <section className="min-w-0 rounded-2xl border border-neutral-200 bg-white shadow-sm">
      {(title || action) && (
        <div className="flex flex-wrap items-center justify-between gap-3 border-b border-neutral-100 px-4 py-3 sm:px-5">
          {title && <h2 className="font-extrabold text-neutral-900">{title}</h2>}
          {action}
        </div>
      )}
      {children}
    </section>
  );
}

export function AdminState({
  error,
  empty,
  loading,
}: {
  error?: Error;
  empty?: string;
  loading?: string;
}) {
  if (error)
    return (
      <div className="p-4">
        <InlineNotice variant="error" role="alert">
          {error.message}
        </InlineNotice>
      </div>
    );
  return (
    <p className="p-4 text-sm text-neutral-600" role="status">
      {loading ?? empty ?? 'Nenhum registro encontrado.'}
    </p>
  );
}

export function AdminPager({
  page,
  more,
  setPage,
}: {
  page: number;
  more: boolean;
  setPage: (page: number) => void;
}) {
  if (page === 1 && !more) return null;
  return (
    <nav
      aria-label="Páginas de resultados"
      className="flex flex-wrap items-center justify-between gap-2 border-t border-neutral-200 p-3"
    >
      <Button
        variant="secondary"
        size="small"
        disabled={page === 1}
        onClick={() => setPage(page - 1)}
      >
        Anterior
      </Button>
      <span className="text-sm text-neutral-600">Página {page}</span>
      <Button variant="secondary" size="small" disabled={!more} onClick={() => setPage(page + 1)}>
        Próxima
      </Button>
    </nav>
  );
}

export function AdminTable({ columns, children }: { columns: string[]; children: ReactNode }) {
  return (
    <div className="overflow-x-auto">
      <table className="w-full text-left text-sm">
        <thead className="bg-neutral-50 text-xs font-bold text-neutral-600">
          <tr>
            {columns.map((column) => (
              <th scope="col" key={column} className="whitespace-nowrap px-4 py-3">
                {column}
              </th>
            ))}
          </tr>
        </thead>
        <tbody className="divide-y divide-neutral-100 text-neutral-900 [&_td]:px-4 [&_td]:py-3 [&_td]:align-top">
          {children}
        </tbody>
      </table>
    </div>
  );
}

export function DetailFields({ fields }: { fields: [string, ReactNode][] }) {
  return (
    <dl className="grid grid-cols-1 gap-4 p-4 sm:grid-cols-2 md:grid-cols-3 sm:p-5">
      {fields.map(([label, value]) => (
        <div className="min-w-0" key={label}>
          <dt className="text-xs font-semibold text-neutral-600">{label}</dt>
          <dd className="mt-1 break-words text-sm font-semibold text-neutral-900">
            {value ?? 'Indisponível'}
          </dd>
        </div>
      ))}
    </dl>
  );
}
