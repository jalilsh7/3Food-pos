/* PersiaCoder POS service worker.
 * Copyright (c) 2026 PersiaCoder. All rights reserved in this original component.
 * Product: PERSIACODER-POS | Component: PCPOS-SERVICE-WORKER
 * Only the application shell and versioned static assets are cached.
 * API responses, authenticated data, and user uploads are never cached.
 */
"use strict";

const CACHE_PREFIX = "persiacoder-pos-shell-";
const LEGACY_CACHE_PREFIXES = ["3food-pos-shell-"];
const CACHE_NAME = CACHE_PREFIX + "v1";
const APP_SHELL = ["/"];

self.addEventListener("install", (event) => {
  event.waitUntil(
    caches.open(CACHE_NAME)
      .then((cache) => cache.addAll(APP_SHELL))
      .then(() => self.skipWaiting())
  );
});

self.addEventListener("activate", (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(
        keys.filter((key) => (key.startsWith(CACHE_PREFIX) && key !== CACHE_NAME) || LEGACY_CACHE_PREFIXES.some((prefix) => key.startsWith(prefix)))
          .map((key) => caches.delete(key))
      ))
      .then(() => self.clients.claim())
  );
});

self.addEventListener("fetch", (event) => {
  const request = event.request;
  if (request.method !== "GET") return;

  const url = new URL(request.url);
  if (url.origin !== self.location.origin) return;

  // Never cache authenticated or mutable API data.
  if (url.pathname.includes("/api/") || url.pathname.includes("/uploads/")) return;

  if (request.mode === "navigate") {
    event.respondWith(
      fetch(request).then((response) => response).catch(async () => {
        const cached = await caches.match("/");
        return cached || Response.error();
      })
    );
    return;
  }

  // Vite emits fingerprinted files under /assets; cache only successful,
  // same-origin static build assets. Other requests remain network-only.
  if (url.pathname.includes("/assets/")) {
    event.respondWith(
      caches.match(request).then((cached) => cached || fetch(request).then((response) => {
        if (response.ok && response.type === "basic") {
          const copy = response.clone();
          void caches.open(CACHE_NAME).then((cache) => cache.put(request, copy));
        }
        return response;
      }))
    );
  }
});
