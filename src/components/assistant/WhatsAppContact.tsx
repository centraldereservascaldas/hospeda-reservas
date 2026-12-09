import { useEffect, useRef, useState } from 'react';

export function WhatsAppContact() {
  const container = useRef<HTMLDivElement>(null);
  const [covered, setCovered] = useState(false);

  useEffect(() => {
    function checkOverlap() {
      const trigger = container.current;
      const panel = document.querySelector('.property-booking-panel');
      if (!trigger || !panel) {
        setCovered(false);
        return;
      }
      const a = trigger.getBoundingClientRect();
      const b = panel.getBoundingClientRect();
      setCovered(a.left < b.right && a.right > b.left && a.top < b.bottom && a.bottom > b.top);
    }

    const mutationObserver = new MutationObserver(checkOverlap);
    mutationObserver.observe(document.body, { childList: true, subtree: true });
    const resizeObserver =
      typeof ResizeObserver === 'undefined' ? null : new ResizeObserver(checkOverlap);
    if (container.current) resizeObserver?.observe(container.current);
    window.addEventListener('scroll', checkOverlap, true);
    window.addEventListener('resize', checkOverlap);
    checkOverlap();
    return () => {
      mutationObserver.disconnect();
      resizeObserver?.disconnect();
      window.removeEventListener('scroll', checkOverlap, true);
      window.removeEventListener('resize', checkOverlap);
    };
  }, []);

  return (
    <div
      ref={container}
      className={`fixed bottom-20 right-4 z-40 sm:bottom-6 sm:right-6 ${covered ? 'invisible pointer-events-none' : ''}`}
    >
      <a
        href="https://wa.me/556434541014"
        target="_blank"
        rel="noopener noreferrer"
        aria-label="Falar com a Central pelo WhatsApp"
        className="flex h-14 w-14 items-center justify-center rounded-full border-2 border-white bg-[#168c4b] text-white shadow-lg hover:bg-[#10733d] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-green-700"
      >
        <svg width="30" height="30" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
          <path d="M20.52 3.48A11.93 11.93 0 0 0 12.04 0C5.43 0 .05 5.38.05 12c0 2.12.55 4.18 1.6 6.01L0 24l6.14-1.61a11.95 11.95 0 0 0 5.9 1.51h.01C18.65 23.9 24 18.52 24 11.91c0-3.19-1.24-6.18-3.48-8.43ZM12.05 21.9h-.01a9.92 9.92 0 0 1-5.06-1.39l-.36-.21-3.64.96.97-3.55-.23-.37a9.92 9.92 0 0 1-1.53-5.34c0-5.46 4.44-9.9 9.9-9.9a9.84 9.84 0 0 1 7 2.9 9.84 9.84 0 0 1 2.9 7.01c0 5.45-4.44 9.89-9.94 9.89Zm5.44-7.42c-.3-.15-1.77-.87-2.04-.97-.27-.1-.47-.15-.67.15-.2.3-.77.97-.94 1.17-.17.2-.34.22-.64.07-.3-.15-1.26-.46-2.4-1.48-.88-.78-1.47-1.75-1.65-2.05-.17-.3-.02-.46.13-.61.13-.13.3-.35.45-.52.15-.17.2-.3.3-.5.1-.2.05-.38-.02-.53-.08-.15-.67-1.61-.92-2.2-.24-.57-.48-.49-.67-.5h-.57c-.2 0-.52.07-.79.37-.27.3-1.04 1.02-1.04 2.48s1.07 2.87 1.22 3.07c.15.2 2.1 3.2 5.1 4.49.72.31 1.28.5 1.72.64.73.23 1.39.2 1.9.12.58-.09 1.77-.72 2.02-1.42.25-.7.25-1.3.17-1.43-.07-.12-.27-.2-.57-.35Z" />
        </svg>
      </a>
    </div>
  );
}
