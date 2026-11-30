import React, { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import App from './App';
import './index.css';
import { readMeasurementConsent } from './utils/measurementConsent';
import { updateMeasurementAttribution } from './utils/measurementAttribution';
import { isSensitiveCheckoutPath } from './utils/checkoutUrl';

const initialPath = window.location.pathname;
if (isSensitiveCheckoutPath(initialPath)) {
  const referrerPolicy = document.createElement('meta');
  referrerPolicy.name = 'referrer';
  referrerPolicy.content = 'no-referrer';
  document.head.append(referrerPolicy);
}

updateMeasurementAttribution(readMeasurementConsent());

const rootElement = document.getElementById('root');
if (rootElement) {
  createRoot(rootElement).render(
    <StrictMode>
      <App />
    </StrictMode>,
  );
}
