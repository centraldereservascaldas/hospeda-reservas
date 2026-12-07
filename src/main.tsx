import React, { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import App from './App';
import './index.css';
import { readMeasurementConsent } from './utils/measurementConsent';
import { updateMeasurementAttribution } from './utils/measurementAttribution';
import { crcnBackendApi } from './services/crcnBackendApi';

updateMeasurementAttribution(readMeasurementConsent());

if (window.location.pathname === '/') {
  void crcnBackendApi.getAccommodations().catch(() => {});
}

const rootElement = document.getElementById('root');
if (rootElement) {
  createRoot(rootElement).render(
    <StrictMode>
      <App />
    </StrictMode>,
  );
}
