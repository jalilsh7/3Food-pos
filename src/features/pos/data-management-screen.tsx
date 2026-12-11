import { useCallback, useEffect, useMemo, useState } from "react";
import { Archive, Download, RotateCcw, Trash2 } from "lucide-react";
import { Btn, Card, Empty, PageHeading } from "./bits";
import { phpApi } from "@/lib/api/php-client";
import { usePos } from "@/lib/pos/store";
import { hydratePosFromServer, type ServerBootstrap } from "./pos-data";

type Resource = "orders" | "customers" | "expenses";
type BulkResource = "orders" | "categories" | "products" | "ingredients" | "customers" | "discounts" | "expenses" | "expense_categories" | "suppliers" | "supplier_purchases" | "templates" | "sms_logs";
type BulkSummary = { resource: BulkResource; label: string; count: number; archived: number; blocked?: number };
type ArchivedItem = { id: string; archiveId?: number; archivedAt?: string; payload?: Record<string, unknown>; orderNumber?: number; customerName?: string; customerPhone?: string; status?: string; totals?: Record<string, unknown> };

const LABELS: Record<Resource, string> = { orders: "فاکتورها و سفارش‌ها", customers: "مشتریان", expenses: "هزینه‌ها" };

function labelOf(resource: Resource, item: Record<string, unknown>): string {
  if (resource === "orders") return `فاکتور شماره ${String(item.number ?? item.orderNumber ?? item.id)} — ${String(item.customerName ?? "مشتری")}`;
  if (resource === "customers") return `${String(item.name ?? "مشتری بدون نام")} — ${String(item.phone ?? "")}`;
  return `${String(item.title ?? item.description ?? "هزینه")} — ${String(item.amount ?? "")} تومان`;
}

function downloadJsonBackup(backup: unknown) {
  const blob = new Blob([JSON.stringify(backup, null, 2)], { type: "application/json;charset=utf-8" });
  const url = URL.createObjectURL(blob);
  const anchor = document.createElement("a");
  anchor.href = url;
  anchor.download = `persiacoder-pos-backup-before-delete-${new Date().toISOString().slice(0, 10)}.json`;
  document.body.appendChild(anchor);
  anchor.click();
  anchor.remove();
  window.setTimeout(() => URL.revokeObjectURL(url), 1500);
}

export function DataManagementScreen() {
  const orders = usePos((s) => s.orders);
  const customers = usePos((s) => s.customers);
  const expenses = usePos((s) => s.expenses);
  const [resource, setResource] = useState<Resource>("orders");
  const [archived, setArchived] = useState<ArchivedItem[]>([]);
  const [busy, setBusy] = useState("");
  const [error, setError] = useState("");
  const [bulkResource, setBulkResource] = useState<BulkResource>("orders");
  const [orderCleanupMode, setOrderCleanupMode] = useState<"safe" | "full_preserve_payments" | "full_delete_payments">("safe");
  const [bulkSummary, setBulkSummary] = useState<BulkSummary[]>([]);
  const [bulkBusy, setBulkBusy] = useState(false);

  const activeItems = useMemo(() => {
    if (resource === "orders") return orders as unknown as Record<string, unknown>[];
    if (resource === "customers") return customers as unknown as Record<string, unknown>[];
    return expenses as unknown as Record<string, unknown>[];
  }, [resource, orders, customers, expenses]);

  const loadBulkSummary = useCallback(async () => {
    try {
      const result = await phpApi.getBulkDataSummary();
      setBulkSummary(result.items);
    } catch (e) {
      setError(e instanceof Error ? e.message : "دریافت آمار پاک‌سازی انجام نشد");
    }
  }, []);

  useEffect(() => {
    let active = true;
    void phpApi.getBulkDataSummary().then((result) => {
      if (active) setBulkSummary(result.items);
    }).catch((e: unknown) => {
      if (active) setError(e instanceof Error ? e.message : "دریافت آمار پاک‌سازی انجام نشد");
    });
    return () => { active = false; };
  }, []);

  const loadArchive = useCallback(async () => {
    try {
      const result = await phpApi.listDataArchive(resource);
      setArchived(result.items ?? []);
      setError("");
    } catch (e) {
      setError(e instanceof Error ? e.message : "دریافت آرشیو انجام نشد");
    }
  }, [resource]);

  useEffect(() => {
    let active = true;
    void phpApi.listDataArchive(resource).then((result) => {
      if (active) { setArchived(result.items ?? []); setError(""); }
    }).catch((e: unknown) => {
      if (active) setError(e instanceof Error ? e.message : "دریافت آرشیو انجام نشد");
    });
    return () => { active = false; };
  }, [resource]);

  async function refreshPos() {
    const snapshot = await phpApi.bootstrap<ServerBootstrap>();
    hydratePosFromServer(snapshot.data, snapshot.next_order, "manager");
  }

  async function runAction(action: "archive" | "restore" | "delete", id: string) {
    const key = `${action}:${id}`;
    if (busy) return;
    if (action === "archive" && !window.confirm("این مورد به آرشیو منتقل شود؟ از فهرست عادی خارج می‌شود و قابل بازیابی خواهد بود.")) return;
    if (action === "restore" && !window.confirm("این مورد از آرشیو خارج و دوباره فعال شود؟")) return;
    setBusy(key); setError("");
    try {
      if (action === "delete") {
        const phrase = window.prompt("برای حذف دائمی، ابتدا نسخه پشتیبان دانلود می‌شود. عبارت «حذف دائمی» را وارد کنید:");
        if (phrase !== "حذف دائمی") return;
        const backup = await phpApi.exportBackup();
        downloadJsonBackup(backup.backup);
        if (!window.confirm("فایل پشتیبان دانلود شد؟ پس از تأیید، حذف دائمی انجام می‌شود.")) return;
      }
      await phpApi.runDataArchiveAction(action, resource, id);
      await refreshPos();
      await loadArchive();
    } catch (e) {
      setError(e instanceof Error ? e.message : "عملیات انجام نشد");
    } finally {
      setBusy("");
    }
  }

  async function clearSelectedResource() {
    if (bulkBusy) return;
    const selected = bulkSummary.find((item) => item.resource === bulkResource);
    if (!selected || selected.count + selected.archived === 0) return;
    const safeCount = selected.resource === "orders" ? Math.max(0, selected.count - (selected.blocked ?? 0)) : selected.count;
    const fullMode = selected.resource === "orders" && orderCleanupMode !== "safe";
    const expectedCount = (fullMode ? selected.count : safeCount) + selected.archived;
    if (selected.resource === "orders" && safeCount === 0 && !fullMode) {
      setError(`هیچ فاکتورِ بدون وابستگی برای حذف وجود ندارد؛ ${(selected.blocked ?? 0).toLocaleString("fa-IR")} فاکتور به‌دلیل سوابق مالی، انبار، تخفیف یا پرداخت حفظ می‌شوند.`);
      return;
    }
    const warning = selected.resource === "orders" && (selected.blocked ?? 0) > 0
      ? `؛ ${(selected.blocked ?? 0).toLocaleString("fa-IR")} فاکتور وابسته حذف نخواهد شد`
      : "";
    const paymentNote = fullMode
      ? (orderCleanupMode === "full_delete_payments" ? "؛ سوابق پرداخت کارتخوان مرتبط نیز حذف می‌شوند" : "؛ سوابق پرداخت کارتخوان حفظ می‌شوند")
      : warning;
    const confirmed = window.confirm(`آیا از پاک‌سازی ${selected.label} مطمئن هستید؟ ${expectedCount.toLocaleString("fa-IR")} رکورد برای حذف در نظر گرفته شده است${paymentNote}. ابتدا نسخه پشتیبان دانلود و سپس پاک‌سازی اجرا می‌شود. این عملیات قابل بازگشت نیست.`);
    if (!confirmed) return;

    setBulkBusy(true);
    setError("");
    try {
      const backup = await phpApi.exportBackup();
      downloadJsonBackup(backup.backup);
      const result = await phpApi.clearBulkData(bulkResource, orderCleanupMode);
      const removed = result.deleted + result.archived_deleted;
      const skippedMessage = result.skipped
        ? `\\n${result.skipped.toLocaleString("fa-IR")} فاکتور به‌دلیل وابستگی حفظ شد.`
        : "";
      const paymentMessage = result.terminal_payments_affected
        ? `\\n${result.terminal_payments_affected.toLocaleString("fa-IR")} سابقه پرداخت کارتخوان ${orderCleanupMode === "full_delete_payments" ? "حذف" : "از فاکتور جدا و حفظ"} شد.`
        : "";

      if (removed === 0) {
        window.alert(result.skipped
          ? `هیچ رکوردی حذف نشد؛ ${result.skipped.toLocaleString("fa-IR")} فاکتور به‌دلیل وابستگی حفظ شدند.`
          : "درخواست اجرا شد، اما هیچ رکوردی برای حذف پیدا نشد. آمار گروه را دوباره بررسی کنید.");
      } else {
        window.alert(`${removed.toLocaleString("fa-IR")} رکورد با موفقیت پاک‌سازی شد.${skippedMessage}${paymentMessage}`);
      }

      try {
        await refreshPos();
        await loadBulkSummary();
        await loadArchive();
      } catch {
        setError("پاک‌سازی در سرور انجام شد، اما تازه‌سازی اطلاعات صفحه کامل نشد. صفحه را دوباره بارگذاری کنید.");
      }
    } catch (e) {
      setError(e instanceof Error ? e.message : "پاک‌سازی انجام نشد؛ هیچ تغییری تأیید نشده است.");
    } finally {
      setBulkBusy(false);
    }
  }

  const archivedLabel = (entry: ArchivedItem) => labelOf(resource, resource === "orders" ? entry as unknown as Record<string, unknown> : (entry.payload ?? {}));

  return (
    <div className="space-y-3">
      <PageHeading title="آرشیو و حذف اطلاعات" description="اطلاعات را جداگانه آرشیو و در صورت نیاز بازیابی کنید. فاکتورهای آرشیوشده همچنان در گزارش‌های مالی محاسبه می‌شوند." />
      <Card className="border-warn/30 space-y-3">
        <div><h3 className="font-bold">پاک‌سازی گروهی اطلاعات</h3><p className="mt-1 text-xs text-muted">فقط مدیر می‌تواند یک گروه از اطلاعات را یک‌جا پاک کند. قبل از عملیات، پشتیبان کامل دانلود می‌شود و گزارش ممیزی ثبت خواهد شد.</p></div>
        <label className="block text-xs font-semibold" htmlFor="bulk-data-resource">گروه اطلاعات</label>
        <select id="bulk-data-resource" value={bulkResource} onChange={(event) => setBulkResource(event.target.value as BulkResource)} disabled={bulkBusy} className="min-h-11 w-full rounded-xl border border-line bg-card px-3 text-sm">
          {bulkSummary.map((item) => <option key={item.resource} value={item.resource}>{item.label}</option>)}
        </select>
        {bulkResource === "orders" ? <div className="space-y-2 rounded-xl border border-line p-3"><p className="text-sm font-semibold">روش پاک‌سازی فروش</p><label className="flex items-start gap-2 text-sm"><input type="radio" name="order-cleanup-mode" checked={orderCleanupMode === "safe"} onChange={() => setOrderCleanupMode("safe")} disabled={bulkBusy}/> <span><strong>پاک‌سازی امن</strong><span className="block text-xs text-muted">فقط فاکتورهای بدون وابستگی حذف شوند.</span></span></label><label className="flex items-start gap-2 text-sm"><input type="radio" name="order-cleanup-mode" checked={orderCleanupMode === "full_preserve_payments"} onChange={() => setOrderCleanupMode("full_preserve_payments")} disabled={bulkBusy}/> <span><strong>پاک‌سازی کامل سوابق داخلی</strong><span className="block text-xs text-muted">بازگردانی موجودی و امتیازها، حذف سوابق داخلی؛ پرداخت‌های کارتخوان حفظ و از فاکتور جدا می‌شوند.</span></span></label><label className="flex items-start gap-2 text-sm"><input type="radio" name="order-cleanup-mode" checked={orderCleanupMode === "full_delete_payments"} onChange={() => setOrderCleanupMode("full_delete_payments")} disabled={bulkBusy}/> <span><strong>پاک‌سازی کامل همراه با پرداخت‌ها</strong><span className="block text-xs text-warn">رکوردهای پرداخت کارتخوان مرتبط نیز حذف می‌شوند؛ برای تراکنش واقعی بانکی توصیه نمی‌شود.</span></span></label></div> : null}
        {(() => { const selected = bulkSummary.find((item) => item.resource === bulkResource); return selected ? <div className="rounded-xl bg-surface p-3 text-sm"><p>رکوردهای فعال: <strong>{selected.count.toLocaleString("fa-IR")}</strong></p><p>رکوردهای آرشیو: <strong>{selected.archived.toLocaleString("fa-IR")}</strong></p>{selected.blocked ? <p className="mt-1 text-xs text-warn">{Math.max(0, selected.count - selected.blocked).toLocaleString("fa-IR")} فاکتور بدون وابستگی قابل پاک‌سازی است؛ {selected.blocked.toLocaleString("fa-IR")} فاکتور دارای سابقه مالی/انبار/تخفیف/پرداخت حفظ می‌شود.</p> : null}</div> : <p className="text-xs text-muted">در حال دریافت آمار...</p>; })()}
        <Btn tone="chili" disabled={bulkBusy || !bulkSummary.find((item) => item.resource === bulkResource) || ((bulkResource === "orders" && orderCleanupMode !== "safe" ? (bulkSummary.find((item) => item.resource === bulkResource)?.count ?? 0) : (bulkResource === "orders" ? Math.max(0, (bulkSummary.find((item) => item.resource === bulkResource)?.count ?? 0) - (bulkSummary.find((item) => item.resource === bulkResource)?.blocked ?? 0)) : (bulkSummary.find((item) => item.resource === bulkResource)?.count ?? 0))) + (bulkSummary.find((item) => item.resource === bulkResource)?.archived ?? 0) === 0)} onClick={() => void clearSelectedResource()}><Trash2 size={15}/> {bulkBusy ? "در حال پاک‌سازی..." : "پاک‌سازی کامل این گروه"}</Btn>
        <p className="text-[11px] text-muted">سوابق ممیزی، کاربران، تنظیمات امنیتی و سوابق مالیِ دارای وابستگی حذف نمی‌شوند. فاکتورهای دارای سابقه مالی/انبار/تخفیف یا پرداخت کارتخوان حفظ می‌شوند؛ سایر فاکتورها پاک می‌شوند.</p>
      </Card>
      <Card className="border-warn/30">
        <p className="text-sm font-semibold">حذف دائمی با احتیاط</p>
        <p className="mt-1 text-xs text-muted">پیش از حذف دائمی، نسخه پشتیبان کامل دانلود می‌شود. حذف فاکتورهایی که سابقه انبار، امتیاز، تخفیف یا پرداخت پایانه دارند برای حفظ صحت سوابق مالی مسدود است.</p>
      </Card>
      <div className="grid grid-cols-3 gap-2">
        {(Object.keys(LABELS) as Resource[]).map((key) => (
          <button key={key} type="button" onClick={() => setResource(key)} className={`min-h-11 rounded-xl border px-2 py-2 text-xs font-semibold ${resource === key ? "border-leaf bg-leaf/10 text-ink" : "border-line bg-card text-muted"}`}>{LABELS[key]}</button>
        ))}
      </div>
      {error ? <div role="alert" className="rounded-xl border border-warn/30 bg-warn/10 p-3 text-sm text-warn">{error}</div> : null}
      <Card>
        <div className="flex items-center justify-between gap-2"><h3 className="font-bold">موارد فعال — {activeItems.length.toLocaleString("fa-IR")}</h3><span className="text-xs text-muted">انتقال به آرشیو</span></div>
        {activeItems.length ? <div className="mt-3 space-y-2">{activeItems.map((item) => {
          const id = String(item.id ?? "");
          return <div key={id} className="flex flex-wrap items-center justify-between gap-2 border-t border-line pt-2">
            <span className="min-w-0 flex-1 text-sm">{labelOf(resource, item)}</span>
            <Btn tone="ghost" disabled={!id || !!busy} onClick={() => void runAction("archive", id)}><Archive size={15}/> آرشیو</Btn>
          </div>;
        })}</div> : <Empty text="مورد فعالی برای این بخش وجود ندارد." />}
      </Card>
      <Card>
        <div className="flex items-center justify-between gap-2"><h3 className="font-bold">آرشیو — {archived.length.toLocaleString("fa-IR")}</h3><Btn tone="ghost" disabled={!!busy} onClick={() => void loadArchive()}>به‌روزرسانی</Btn></div>
        {archived.length ? <div className="mt-3 space-y-2">{archived.map((entry) => <div key={entry.id} className="flex flex-wrap items-center justify-between gap-2 border-t border-line pt-2">
          <div className="min-w-0 flex-1"><p className="text-sm">{archivedLabel(entry)}</p><p className="text-[11px] text-muted">{entry.archivedAt ? new Date(entry.archivedAt.replace(" ", "T") + (entry.archivedAt.endsWith("Z") ? "" : "Z")).toLocaleString("fa-IR") : "آرشیو شده"}</p></div>
          <div className="flex gap-1"><Btn tone="ghost" disabled={!!busy} onClick={() => void runAction("restore", entry.id)}><RotateCcw size={14}/> بازیابی</Btn><Btn tone="ghost" disabled={!!busy} onClick={() => void runAction("delete", entry.id)}><Trash2 size={14}/> حذف دائمی</Btn></div>
        </div>)}</div> : <Empty text="در این بخش مورد آرشیوشده‌ای وجود ندارد." />}
      </Card>
      <p className="text-xs text-muted"><Download size={13} className="ml-1 inline"/> فایل پشتیبان قبل از حذف در دستگاه شما دانلود می‌شود؛ آن را در محل امن نگهداری کنید.</p>
    </div>
  );
}
