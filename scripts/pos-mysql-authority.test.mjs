import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";

const store = readFileSync(new URL("../src/lib/pos/store.ts", import.meta.url), "utf8");
const app = readFileSync(new URL("../src/features/pos/app.tsx", import.meta.url), "utf8");
const posData = readFileSync(new URL("../src/features/pos/pos-data.ts", import.meta.url), "utf8");

test("POS business state is not persisted through Zustand browser-storage middleware", () => {
  assert.ok(!store.includes("zustand/middleware"));
  assert.ok(!/\bpersist\s*\(/.test(store));
  for (const key of ["categories: []", "products: []", "orders: []", "nextOrder: 1"]) assert.ok(store.includes(key));
  assert.ok(!store.includes("resetDemo"));
});

test("the app hydrates role-scoped business data from the PHP/MySQL bootstrap", () => {
  assert.ok(app.includes("phpApi.bootstrap<ServerBootstrap>"));
  assert.ok(app.includes("hydratePosFromServer(snapshot.data, snapshot.next_order, role)"));
  assert.ok(posData.includes("export function hydratePosFromServer"));
  assert.ok(posData.includes("export function resetPosForRole"));
});

test("legacy data is only read by the explicit one-time migration helper", () => {
  assert.ok(posData.includes('window.localStorage.getItem("grillcash-v1")'));
  assert.ok(posData.includes("export function readLegacyBrowserPosState"));
  assert.ok(posData.includes('smsUser: "",\n        smsKey: "",\n        smsFrom: "",'));
  assert.ok(!app.includes('window.localStorage.getItem("grillcash-v1")'));
  assert.ok(app.includes('`3food:dashboard-numbers-visible:${user.id}`'));
  assert.ok(app.includes("window.localStorage.getItem"));
  assert.ok(app.includes("window.localStorage.setItem"));
});


const bulkCleanup = readFileSync(new URL("../php-backend/private/routes/bulk-data-management.php", import.meta.url), "utf8");
const dataManagementScreen = readFileSync(new URL("../src/features/pos/data-management-screen.tsx", import.meta.url), "utf8");

test("bulk sales cleanup deletes only orders without ledger dependencies", () => {
  assert.ok(bulkCleanup.includes("DELETE o FROM pos_orders o WHERE NOT EXISTS"));
  assert.ok(bulkCleanup.includes("NOT EXISTS (SELECT 1 FROM pos_order_effects e WHERE e.order_id=o.id)"));
  assert.ok(bulkCleanup.includes("NOT EXISTS (SELECT 1 FROM pos_discount_redemptions d WHERE d.order_id=o.id)"));
  assert.ok(bulkCleanup.includes("NOT EXISTS (SELECT 1 FROM pos_terminal_payments t WHERE t.order_id=o.id)"));
  assert.ok(bulkCleanup.includes("'skipped'=>$resource==='orders'&&$mode==='safe'?$blocked:0"));
  assert.ok(bulkCleanup.includes("if($remaining===0)"));
  assert.ok(dataManagementScreen.includes("safeCount === 0"));
  assert.ok(dataManagementScreen.includes("فاکتور دارای سابقه مالی/انبار/تخفیف/پرداخت حفظ می‌شود"));
});


test("full sales cleanup reverses internal ledgers and makes terminal payment handling explicit", () => {
  assert.ok(bulkCleanup.includes("full_preserve_payments"));
  assert.ok(bulkCleanup.includes("full_delete_payments"));
  assert.ok(bulkCleanup.includes("Loyalty points from a selected order have already been spent"));
  assert.ok(bulkCleanup.includes("SET order_id=NULL"));
  assert.ok(bulkCleanup.includes("DELETE FROM pos_terminal_payments WHERE order_id IN"));
  assert.ok(bulkCleanup.includes("effects_reversed"));
  assert.ok(bulkCleanup.includes("AND reversed_at IS NULL GROUP BY discount_id"));
  assert.ok(dataManagementScreen.includes("پاک‌سازی کامل سوابق داخلی"));
  assert.ok(dataManagementScreen.includes("پاک‌سازی کامل همراه با پرداخت‌ها"));
  assert.ok(dataManagementScreen.includes("orderCleanupMode"));
});


test("bulk cleanup uses a normal confirmation and does not require a typed phrase", () => {
  assert.ok(dataManagementScreen.includes("window.confirm(`آیا از پاک‌سازی"));
  assert.ok(!dataManagementScreen.includes('phrase !== "پاک‌سازی"'));
  assert.ok(dataManagementScreen.includes("phpApi.clearBulkData(bulkResource, orderCleanupMode)"));
  assert.ok(!bulkCleanup.includes("($body['phrase']??'')!=='پاک‌سازی'"));
});

test("bulk order cleanup locks the existing counter_value column, not a nonexistent id", () => {
  assert.ok(bulkCleanup.includes("SELECT counter_value FROM pos_counters WHERE counter_key='order_number' FOR UPDATE"));
  assert.ok(!bulkCleanup.includes("SELECT id FROM pos_counters"));
});
