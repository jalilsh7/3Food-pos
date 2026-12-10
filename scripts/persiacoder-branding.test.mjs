// Copyright (c) 2026 PersiaCoder. All rights reserved in this original test.
// Product: PERSIACODER-POS | Component: PCPOS-BRANDING-REGRESSION-TESTS

import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";

const read = (path) => readFileSync(new URL(`../${path}`, import.meta.url), "utf8");

test("customer-facing browser and PWA metadata use the official product name", () => {
  const html = read("index.html");
  const manifest = read("public/manifest.webmanifest");
  const php = read("php-backend/public/api/index.php");
  const appearance = read("src/lib/appearance.tsx");

  assert.match(html, /<title>PersiaCoder POS<\/title>/);
  assert.match(html, /application-name" content="PersiaCoder POS"/);
  assert.match(manifest, /"name": "PersiaCoder POS"/);
  assert.match(php, /'name' => 'PersiaCoder POS'/);
  assert.match(appearance, /"PersiaCoder POS"/);
});

test("copyright notice is included in cPanel release packaging", () => {
  const notice = read("COPYRIGHT.md");
  const packager = read("scripts/package-cpanel.mjs");
  const packageJson = read("package.json");

  assert.match(notice, /PERSIACODER-POS/);
  assert.match(packager, /COPYRIGHT\.md/);
  assert.match(packager, /productName: "PersiaCoder POS"/);
  assert.match(packager, /persiacoder-pos-v2-update\.zip/);
  assert.match(packageJson, /PersiaCoder POS/);
});

test("existing customer identifiers remain available for backward compatibility", () => {
  assert.match(read("php-backend/private/config.example.php"), /3FOODPOSSESSID/);
  assert.match(read("src/lib/pos/alerts.ts"), /3food-pos-alerts-v1:/);
  assert.match(read("src/features/pos/app.tsx"), /3food:dashboard-numbers-visible:/);
  assert.match(read("src/features/pos/terminal-settings.tsx"), /3food-terminal-agent/);
  assert.match(read("php-backend/private/services/woocommerce-client.php"), /3food-woocommerce-v1/);
  assert.match(read("terminal-agent/terminal-agent.example.json"), /pos\.3food\.ir/);
});

test("service worker uses the new cache namespace and recognizes the old cache only for cleanup", () => {
  const sw = read("public/sw.js");
  assert.match(sw, /CACHE_PREFIX = "persiacoder-pos-shell-"/);
  assert.match(sw, /LEGACY_CACHE_PREFIXES = \["3food-pos-shell-"\]/);
});

test("owner-only security notes are excluded from Git", () => {
  assert.match(read(".gitignore"), /OWNER-PRIVATE-SECURITY\.md/);
});
