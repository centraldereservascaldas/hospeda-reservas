.home-loading {
  box-sizing: border-box;
  min-height: 70vh;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 12px;
  padding: 24px;
  color: #62685e;
  font-family: system-ui, sans-serif;
}
.home-loading__spinner {
  width: 20px;
  height: 20px;
  border: 2px solid #e5e7eb;
  border-top-color: #c2410c;
  border-radius: 50%;
}
.home-loading p {
  margin: 0;
  font-size: 14px;
}
@media (prefers-reduced-motion: no-preference) {
  .home-loading__spinner {
    animation: home-loading-spin 0.8s linear infinite;
  }
}
@keyframes home-loading-spin {
  to { transform: rotate(360deg); }
}

.home-initial-highlight {
  box-sizing: border-box;
  width: min(100% - 32px, 1120px);
  margin: 16px auto 24px;
  overflow: hidden;
  border: 1px solid #e7e7df;
  border-radius: 24px;
  background: #fff;
  box-shadow: 0 12px 30px rgb(36 40 35 / 8%);
  font-family: system-ui, sans-serif;
}
.home-initial-highlight[hidden] {
  display: none;
}
.home-initial-highlight a {
  display: grid;
  grid-template-columns: minmax(0, 1.2fr) minmax(220px, 0.8fr);
  min-height: 0;
  color: #242823;
  text-decoration: none;
}
.home-initial-highlight picture {
  display: block;
  aspect-ratio: 4 / 3;
  min-width: 0;
  overflow: hidden;
  background: #f4f3e9;
}
.home-initial-highlight__image {
  display: block;
  width: 100%;
  height: 100%;
  object-fit: cover;
}
.home-initial-highlight__content {
  display: flex;
  flex-direction: column;
  justify-content: center;
  gap: 12px;
  padding: 28px;
}
.home-initial-highlight__content > span:first-child {
  color: #6d705f;
  font-size: 11px;
  font-weight: 800;
  letter-spacing: .12em;
  text-transform: uppercase;
}
.home-initial-highlight__content strong {
  font-size: clamp(1.25rem, 2.5vw, 2rem);
  line-height: 1.15;
}
.home-initial-highlight__content > span:last-child {
  color: #9a3412;
  font-size: 13px;
  font-weight: 800;
}
.home-initial-highlight a:focus-visible {
  outline: 3px solid #c2410c;
  outline-offset: -5px;
}
@media (max-width: 767px) {
  .home-initial-highlight {
    width: min(100% - 24px, 640px);
    margin: 12px auto 20px;
    border-radius: 18px;
  }
  .home-initial-highlight a {
    display: block;
  }
  .home-initial-highlight picture {
    width: 100%;
  }
  .home-initial-highlight__content {
    gap: 8px;
    padding: 18px 20px 20px;
  }
}
