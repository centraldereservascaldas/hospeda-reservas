import assert from 'node:assert/strict';
import test, { afterEach } from 'node:test';
import { JSDOM } from 'jsdom';
import QRCode from 'qrcode';

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'http://localhost' });
Object.assign(globalThis, {
  window: dom.window,
  document: dom.window.document,
  HTMLElement: dom.window.HTMLElement,
  Node: dom.window.Node,
});
const React = (await import('react')).default;
const { cleanup, render, screen, waitFor } = await import('@testing-library/react');
const { PixQrImage } = await import('../src/components/booking/PixQrImage.tsx');
const original = QRCode.toDataURL;
afterEach(() => {
  cleanup();
  QRCode.toDataURL = original;
});

test('generates the image from the Pix code', async () => {
  QRCode.toDataURL = (async (code: string) => {
    assert.equal(code, 'pix-code');
    return 'data:image/png;base64,generated';
  }) as typeof QRCode.toDataURL;
  render(React.createElement(PixQrImage, { copyPaste: 'pix-code', qrCodeBase64: null }));
  await waitFor(() =>
    assert.equal(screen.getByRole('img').getAttribute('src'), 'data:image/png;base64,generated'),
  );
});

test('explains the fallback when image generation fails', async () => {
  QRCode.toDataURL = (async () => {
    throw new Error('generation failed');
  }) as typeof QRCode.toDataURL;
  render(React.createElement(PixQrImage, { copyPaste: 'pix-code', qrCodeBase64: null }));
  await waitFor(() =>
    assert.match(screen.getByRole('status').textContent ?? '', /Use o código Pix/),
  );
});

test('uses an existing gateway image', () => {
  render(React.createElement(PixQrImage, { copyPaste: 'pix-code', qrCodeBase64: 'gateway-image' }));
  assert.equal(screen.getByRole('img').getAttribute('src'), 'data:image/png;base64,gateway-image');
});
