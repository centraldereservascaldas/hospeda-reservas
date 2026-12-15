import { lagoaTicketPrice, lagoaWarning } from './lagoaPolicy';
import { useRef, useState } from 'react';
import { Images, X } from 'lucide-react';

const photos = [
  { file: 'HOT_HALF', name: 'Hot Half' },
  { file: 'ECO_PRAIA', name: 'EcoPraia' },
  { file: 'FURIOSO-1', name: 'Furioso' },
].map(({ file, name }) => ({
  name,
  src: `https://midias.lagoaparquesehoteis.com.br/wp-content/uploads/2025/11/${file}.jpg.webp`,
}));

export function LagoaPreviewGallery() {
  const dialog = useRef<HTMLDialogElement>(null);
  const trigger = useRef<HTMLButtonElement>(null);
  const [index, setIndex] = useState(0);
  return (
    <>
      <button
        ref={trigger}
        type="button"
        aria-haspopup="dialog"
        onClick={() => dialog.current?.showModal()}
        className="relative block w-full overflow-hidden rounded-t-xl bg-teal-900 text-white focus-visible:outline-2 focus-visible:outline-orange-700"
      >
        <img alt="" src={photos[1].src} className="h-24 w-full object-cover" />
        <span className="absolute bottom-2 right-2 flex items-center gap-2 rounded-full bg-slate-950/80 px-3 py-2 text-xs font-semibold">
          <Images size={16} aria-hidden="true" />
          Fotos e detalhes
        </span>
      </button>
      <dialog
        ref={dialog}
        aria-labelledby="lagoa-title"
        aria-modal="true"
        onClose={() => trigger.current?.focus()}
        className="fixed inset-0 m-auto max-h-[90dvh] w-[92vw] max-w-lg overflow-auto rounded-3xl bg-white p-4 text-slate-900 shadow-xl backdrop:bg-slate-950/60"
      >
        <div className="flex items-center justify-between">
          <h2 id="lagoa-title" className="text-lg font-bold">
            Lagoa Termas Parque
          </h2>
          <button
            type="button"
            aria-label="Fechar fotos e detalhes"
            className="grid size-11 place-items-center rounded-full"
            onClick={() => dialog.current?.close()}
          >
            <X size={20} />
          </button>
        </div>
        <img
          className="aspect-[5/3] w-full rounded-xl object-cover"
          src={photos[index].src}
          alt={photos[index].name}
        />
        <div className="my-3 flex flex-wrap gap-1">
          {photos.map(({ name }, i) => (
            <button
              key={name}
              type="button"
              aria-pressed={i === index}
              className="min-h-11 rounded-full px-3 text-sm font-semibold aria-pressed:bg-teal-800 aria-pressed:text-white"
              onClick={() => setIndex(i)}
            >
              {name}
            </button>
          ))}
        </div>
        <p className="text-sm leading-6">
          Aproveite a piscina de ondas da EcoPraia ou os toboáguas Hot Half e Furioso em Caldas
          Novas.
        </p>
        <p className="mt-3 text-sm leading-6">
          R$ {lagoaTicketPrice} por pessoa a partir de 11 anos. Leve um documento de identificação. O parque fecha
          às segundas-feiras.
        </p>
        <p className="mt-3 text-sm font-semibold">
          {lagoaWarning}
        </p>
      </dialog>
    </>
  );
}
