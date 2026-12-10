/* Copyright (c) 2026 PersiaCoder. All rights reserved in this original component. Product: PERSIACODER-POS | Component: PCPOS-PWA */
/**
 * Registers the same-origin PWA service worker in production builds only.
 * The service worker deliberately excludes API responses and private data.
 */
export function registerPwaServiceWorker(): void {
  if (!import.meta.env.PROD || typeof window === "undefined" || !("serviceWorker" in navigator)) {
    return;
  }

  const baseUrl = import.meta.env.BASE_URL;
  const serviceWorkerUrl = new URL("sw.js", window.location.origin + baseUrl).toString();

  window.addEventListener("load", () => {
    void navigator.serviceWorker.register(serviceWorkerUrl, { scope: baseUrl }).catch((error: unknown) => {
      // Registration is an enhancement; it must never prevent POS startup.
      if (import.meta.env.DEV) console.warn("PersiaCoder PWA service worker registration failed", error);
    });
  }, { once: true });
}
