import { useCallback, useEffect, useState } from "react";
import { RefreshCw, CheckCircle2, XCircle, Clock3, AlertTriangle } from "lucide-react";
import { Btn, Card, PageHeading } from "./bits";
import { money, type Role } from "@/lib/pos/model";
import { phpApi, type TerminalPayment } from "@/lib/api/php-client";

type LedgerPayment = TerminalPayment & { operator_name?: string };
const moneyRial = (amount: number) => money(Math.round(amount / 10));
const statusLabel: Record<string,string> = {
  queued: "در صف ارسال", processing: "در حال پردازش", approved: "تأییدشده",
  declined: "ردشده", cancelled: "لغوشده", unknown: "نامشخص", expired: "منقضی",
};
const statusTone: Record<string,string> = {
  queued: "text-amber-700 bg-amber-50", processing: "text-blue-700 bg-blue-50",
  approved: "text-green-700 bg-green-50", declined: "text-red-700 bg-red-50",
  cancelled: "text-muted bg-surface", unknown: "text-red-700 bg-red-50", expired: "text-muted bg-surface",
};
function dateFa(value?: string) {
  if (!value) return "—";
  const date = new Date(value.includes("Z") ? value : value.replace(" ", "T") + "Z");
  return Number.isNaN(date.getTime()) ? value : new Intl.DateTimeFormat("fa-IR",{dateStyle:"short",timeStyle:"short"}).format(date);
}
export function TransactionsScreen({ role }: { role: Role }) {
  const [items,setItems] = useState<LedgerPayment[]>([]);
  const [pendingOrders,setPendingOrders] = useState<Array<{id:string;order_number:number;amount:number;created_at:string;operator_name?:string}>>([]);
  const [busy,setBusy] = useState(false);
  const [error,setError] = useState("");
  const [filter,setFilter] = useState("all");
  const [notes,setNotes] = useState<Record<string,string>>({});
  const [working,setWorking] = useState<string|null>(null);
  const load = useCallback(async () => {
    setBusy(true);
    try { const result=await phpApi.listTerminalPayments(); setItems(result.items); setPendingOrders(result.pending_orders??[]); setError(""); }
    catch(e) { setError(e instanceof Error?e.message:"دریافت تراکنش‌ها ناموفق بود"); }
    finally { setBusy(false); }
  },[]);
  useEffect(()=>{const initial=window.setTimeout(()=>void load(),0);const timer=window.setInterval(()=>void load(),15000);return()=>{window.clearTimeout(initial);window.clearInterval(timer);};},[load]);
  async function reconcile(item:LedgerPayment,decision:"complete"|"cancel") {
    const note=(notes[item.id]??"").trim();
    if(note.length<4){window.alert("برای ثبت اقدام مدیریتی، توضیح حداقل چهارحرفی وارد کنید.");return;}
    const action=decision==="complete"?"تکمیل":"لغو";
    if(!window.confirm(`آیا از ${action} دستی تراکنش ${moneyRial(item.amount)} اطمینان دارید؟ این اقدام در سوابق مدیریتی ثبت می‌شود.`))return;
    setWorking(item.id);
    try { await phpApi.reconcileTerminalPayment(item.id,decision,note);setNotes(current=>({...current,[item.id]:""}));await load(); }
    catch(e) { window.alert(e instanceof Error?e.message:"تعیین‌تکلیف انجام نشد"); }
    finally { setWorking(null); }
  }
  const visible=items.filter(item=>filter==="all"||item.status===filter);
  const unresolved=items.filter(item=>["queued","processing","unknown","expired"].includes(item.status)).length+pendingOrders.length;
  return <div className="space-y-4">
    <div className="flex flex-wrap items-center justify-between gap-3">
      <PageHeading title="تراکنش‌های کارتخوان" description="گزارش درخواست‌ها، نتیجه کارتخوان و تعیین‌تکلیف مدیریتی تراکنش‌ها" />
      <Btn tone="ghost" onClick={()=>void load()} disabled={busy}><RefreshCw size={16} className={busy?"animate-spin":""}/> به‌روزرسانی</Btn>
    </div>
    <div className="grid gap-3 sm:grid-cols-3">
      <Card><p className="text-sm text-muted">کل تراکنش‌های نمایش‌داده‌شده</p><p className="mt-1 text-2xl font-extrabold">{items.length.toLocaleString("fa-IR")}</p></Card>
      <Card><p className="text-sm text-muted">نیازمند پیگیری</p><p className="mt-1 text-2xl font-extrabold">{unresolved.toLocaleString("fa-IR")}</p></Card>
      <Card><p className="text-sm text-muted">تأییدشده</p><p className="mt-1 text-2xl font-extrabold">{items.filter(x=>x.status==="approved").length.toLocaleString("fa-IR")}</p></Card>
    </div>
    {error?<p role="alert" className="rounded-xl border border-red-300 bg-red-50 p-3 text-sm text-red-800">{error}</p>:null}
    <div className="flex flex-wrap gap-2">
      {["all","queued","processing","approved","declined","cancelled","unknown","expired"].map(value=><button key={value} onClick={()=>setFilter(value)} className={`rounded-full border px-3 py-2 text-xs font-semibold ${filter===value?"border-leaf bg-leaf text-white":"border-line bg-surface"}`}>{value==="all"?"همه":statusLabel[value]}</button>)}
    </div>
    {pendingOrders.length>0&&filter==="all"?<><h2 className="font-bold">سفارش‌های کارتخوان بدون درخواست ارسال</h2>{pendingOrders.map(order=><Card key={order.id} className="space-y-3"><div className="flex flex-wrap items-center justify-between gap-2"><div><p className="font-bold">سفارش #{order.order_number.toLocaleString("fa-IR")} · {money(order.amount)}</p><p className="text-xs text-muted">ثبت‌کننده: {order.operator_name||"—"} · {dateFa(order.created_at)}</p></div><span className="rounded-full bg-amber-50 px-3 py-1 text-xs font-bold text-amber-800">در انتظار پرداخت</span></div><p className="text-xs font-semibold text-warn">برای این سفارش هنوز درخواست کارتخوان ثبت نشده است؛ فقط پس از بررسی رسید یا گردش حساب، وضعیت را دستی تغییر دهید.</p>{role==="manager"?<><textarea className="w-full rounded-xl border border-line bg-bg p-3 text-sm" rows={2} value={notes["order:"+order.id]??""} onChange={e=>setNotes(current=>({...current,["order:"+order.id]:e.target.value}))} placeholder="علت و مستند بررسی را بنویسید..." /><div className="flex flex-wrap gap-2"><Btn onClick={async()=>{const note=(notes["order:"+order.id]??"").trim();if(note.length<4){window.alert("توضیح حداقل چهارحرفی الزامی است.");return;}if(!window.confirm("تأیید دستی پرداخت این سفارش؟"))return;setWorking("order:"+order.id);try{await phpApi.reconcilePendingOrderPayment(order.id,"complete",note);await load();}catch(e){window.alert(e instanceof Error?e.message:"تعیین‌تکلیف ناموفق بود");}finally{setWorking(null);}}} disabled={working==="order:"+order.id}><CheckCircle2 size={16}/> تکمیل دستی</Btn><Btn tone="ghost" className="border-red-300 text-red-700" onClick={async()=>{const note=(notes["order:"+order.id]??"").trim();if(note.length<4){window.alert("توضیح حداقل چهارحرفی الزامی است.");return;}if(!window.confirm("لغو دستی وضعیت پرداخت این سفارش؟"))return;setWorking("order:"+order.id);try{await phpApi.reconcilePendingOrderPayment(order.id,"cancel",note);await load();}catch(e){window.alert(e instanceof Error?e.message:"تعیین‌تکلیف ناموفق بود");}finally{setWorking(null);}}} disabled={working==="order:"+order.id}><XCircle size={16}/> لغو دستی</Btn></div></>:null}</Card>)}</>:null}
    {visible.length===0&&(filter!=="all"||pendingOrders.length===0)?<Card><p className="py-6 text-center text-sm text-muted">تراکنشی برای این فیلتر ثبت نشده است.</p></Card>:visible.map(item=><Card key={item.id} className="space-y-3">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div><p className="font-bold">{item.terminal_name||"کارتخوان"} · {money(item.amount)}</p><p className="mt-1 text-xs text-muted">شناسه: {item.id}</p></div>
        <span className={`rounded-full px-3 py-1 text-xs font-bold ${statusTone[item.status]??"bg-surface"}`}>{statusLabel[item.status]??item.status}</span>
      </div>
      <div className="grid gap-2 text-xs text-muted sm:grid-cols-3">
        <p>اپراتور: {item.operator_name||"—"}</p><p>زمان درخواست: {dateFa(item.requested_at)}</p><p>پایان: {dateFa(item.completed_at ?? undefined)}</p>
        <p>شماره سفارش: {item.order_id??"متصل نشده"}</p><p>کد پاسخ: {item.response_code||"—"}</p><p>شماره پیگیری: {item.trace_number||item.retrieval_reference_number||"—"}</p>
      </div>
      {item.response_message?<p className="rounded-lg bg-surface p-2 text-xs text-muted">پیام: {item.response_message}</p>:null}
      {role==="manager"&&["queued","unknown","expired"].includes(item.status)?<div className="space-y-2 border-t border-line pt-3">
        <p className="flex items-center gap-2 text-xs font-semibold text-warn"><AlertTriangle size={15}/> اقدام دستی فقط پس از بررسی رسید و گردش حساب انجام شود.</p>
        <textarea className="w-full rounded-xl border border-line bg-bg p-3 text-sm" rows={2} value={notes[item.id]??""} onChange={e=>setNotes(current=>({...current,[item.id]:e.target.value}))} placeholder="علت و مستند بررسی را بنویسید..." />
        <div className="flex flex-wrap gap-2">
          <Btn onClick={()=>void reconcile(item,"complete")} disabled={working===item.id}><CheckCircle2 size={16}/> تکمیل دستی</Btn>
          <Btn tone="ghost" className="border-red-300 text-red-700" onClick={()=>void reconcile(item,"cancel")} disabled={working===item.id}><XCircle size={16}/> لغو دستی</Btn>
        </div>
      </div>:null}
      {item.status==="processing"?<p className="flex items-center gap-2 text-xs text-muted"><Clock3 size={14}/> در حال پردازش؛ تا روشن‌شدن نتیجه، اقدام دستی غیرفعال است.</p>:null}
    </Card>)}
  </div>;
}
