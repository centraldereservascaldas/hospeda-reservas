import { useEffect, useState } from 'react';
import QRCode from 'qrcode';

type PixQrImageProps = {
  copyPaste: string | null;
  qrCodeBase64: string | null;
};

export function PixQrImage({ copyPaste, qrCodeBase64 }: PixQrImageProps) {
  const [generated, setGenerated] = useState<{ code: string; image: string | null } | null>(null);

  useEffect(() => {
    if (qrCodeBase64 || !copyPaste) return;
    let active = true;
    void QRCode.toDataURL(copyPaste, { width: 256, margin: 2, errorCorrectionLevel: 'M' })
      .then((image) => {
        if (active) setGenerated({ code: copyPaste, image });
      })
      .catch(() => {
        if (active) setGenerated({ code: copyPaste, image: null });
      });
    return () => {
      active = false;
    };
  }, [copyPaste, qrCodeBase64]);

  const image = qrCodeBase64
    ? `data:image/png;base64,${qrCodeBase64}`
    : generated?.code === copyPaste
      ? generated.image
      : null;
  if (image) {
    return (
      <img
        src={image}
        alt="QR Code Pix para pagamento"
        className="mx-auto h-48 w-48 rounded-xl border border-neutral-200 bg-white p-2"
      />
    );
  }
  if (!copyPaste) return null;
  return (
    <p role="status" className="text-sm">
      {generated?.code === copyPaste
        ? 'Não foi possível gerar o QR Code. Use o código Pix abaixo.'
        : 'Preparando QR Code…'}
    </p>
  );
}
