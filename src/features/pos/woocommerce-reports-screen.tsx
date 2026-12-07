import { useEffect, useState } from "react";
import { Btn, Card, Empty, Field, PageHeading, inputCls } from "./bits";
import { phpApi } from "@/lib/api/php-client";
import { money } from "@/lib/pos/model";

type SiteReport = {
  from:string;to:string;syncedAt:string;ordersTotal:number;orders:number;cancelled:number;
  gross:number;net:number;discounts:number;shipping:number;tax:number;refunds:number;averageOrder:number;
  statuses:Record<string,number>;payments:Record<string,number>;
  products:Array<{name:string;quantity:number;revenue:number}>;
  coupons:Record<string,number>;uniqueCustomers:number;
  daily:Array<{date:string;sales:number}>;
};
const statusLabel:Record<string,string>={pending:"در انتظار پرداخت",processing:"در حال انجام",on_hold:"متوقف",completed:"تکمیل‌شده",cancelled:"لغوشده",refunded:"مستردشده",failed:"ناموفق"};
export function WooCommerceReportsScreen(){
  const today=new Date().toLocaleDateString("en-CA",{timeZone:"Asia/Tehran"});
  const [from,setFrom]=useState(()=>today.slice(0,8)+"01");
  const [to,setTo]=useState(today);
  const [report,setReport]=useState<SiteReport|null>(null);
  const [busy,setBusy]=useState(false);
  const [error,setError]=useState("");
  async function load(){try{const r=await phpApi.getWooCommerceReport();setReport(r.report);setError("");}catch(e){setError(e instanceof Error?e.message:"گزارش سایت دریافت نشد");}}
  useEffect(()=>{
    let active=true;
    phpApi.getWooCommerceReport().then(r=>{if(active){setReport(r.report);setError("");}}).catch(e=>{if(active)setError(e instanceof Error?e.message:"گزارش سایت دریافت نشد");});
    return ()=>{active=false;};
  },[]);
  async function sync(){if(busy)return;setBusy(true);setError("");try{const r=await phpApi.syncWooCommerceReport(from,to);setReport(r.report); }catch(e){setError(e instanceof Error?e.message:"همگام‌سازی گزارش سایت انجام نشد");}finally{setBusy(false);}}
  const statusRows=Object.entries(report?.statuses||{}).sort((a,b)=>b[1]-a[1]);
  const paymentRows=Object.entries(report?.payments||{});
  const couponRows=Object.entries(report?.coupons||{});
  return <div className="pos-woocommerce-reports-screen space-y-4">
    <PageHeading title="گزارش‌های سایت" description="تحلیل سفارش‌ها و عملکرد فروشگاه اینترنتی ووکامرس؛ مستقل از گزارش فروش صندوق."/>
    <Card className="grid gap-3 sm:grid-cols-[1fr_1fr_auto_auto] sm:items-end print:hidden">
      <Field label="از تاریخ"><input className={inputCls} type="date" value={from} max={to} onChange={e=>setFrom(e.target.value)}/></Field>
      <Field label="تا تاریخ"><input className={inputCls} type="date" value={to} min={from} onChange={e=>setTo(e.target.value)}/></Field>
      <Btn onClick={()=>void sync()} disabled={busy||!from||!to}>{busy?"در حال دریافت از سایت...":"به‌روزرسانی گزارش سایت"}</Btn>
      <Btn tone="ghost" onClick={()=>void load()} disabled={busy}>نمایش آخرین ذخیره</Btn>
    </Card>
    {error?<p role="status" className="text-sm text-warn">{error}</p>:null}
    {!report?<Card><Empty text="هنوز گزارشی از سایت ذخیره نشده است. بازه موردنظر را انتخاب و «به‌روزرسانی گزارش سایت» را اجرا کنید."/></Card>:<>
      <p className="text-xs text-muted">بازه گزارش: {report.from} تا {report.to} · آخرین دریافت: {new Date(report.syncedAt).toLocaleString("fa-IR")}</p>
      <div className="grid gap-3 sm:grid-cols-4">
        <Card><p className="text-xs text-muted">فروش خالص سایت</p><p className="text-lg font-bold">{money(report.net)}</p></Card>
        <Card><p className="text-xs text-muted">فروش ناخالص</p><p className="text-lg font-bold">{money(report.gross)}</p></Card>
        <Card><p className="text-xs text-muted">سفارش‌های معتبر</p><p className="text-lg font-bold">{report.orders.toLocaleString("fa-IR")}</p></Card>
        <Card><p className="text-xs text-muted">میانگین سفارش</p><p className="text-lg font-bold">{money(report.averageOrder)}</p></Card>
      </div>
      <div className="grid gap-3 sm:grid-cols-4">
        <Card><p className="text-xs text-muted">تخفیف‌ها</p><p className="font-bold">{money(report.discounts)}</p></Card>
        <Card><p className="text-xs text-muted">هزینه ارسال</p><p className="font-bold">{money(report.shipping)}</p></Card>
        <Card><p className="text-xs text-muted">مالیات</p><p className="font-bold">{money(report.tax)}</p></Card>
        <Card><p className="text-xs text-muted">بازپرداخت</p><p className="font-bold">{money(report.refunds)}</p></Card>
      </div>
      <div className="grid gap-3 lg:grid-cols-2">
        <Card><h3 className="mb-3 font-semibold">وضعیت سفارش‌ها</h3>{statusRows.length?statusRows.map(([s,n])=><p key={s} className="flex justify-between border-b border-line py-2 text-sm"><span>{statusLabel[s]||s}</span><b>{n.toLocaleString("fa-IR")}</b></p>):<Empty text="اطلاعات وضعیت سفارش موجود نیست"/>}</Card>
        <Card><h3 className="mb-3 font-semibold">فروش بر اساس روش پرداخت</h3>{paymentRows.length?paymentRows.map(([name,value])=><p key={name} className="flex justify-between border-b border-line py-2 text-sm"><span>{name}</span><b>{money(value)}</b></p>):<Empty text="اطلاعات پرداخت موجود نیست"/>}</Card>
        <Card><h3 className="mb-3 font-semibold">محصولات پرفروش سایت</h3>{report.products.length?report.products.slice(0,20).map(p=><p key={p.name} className="flex flex-wrap justify-between gap-2 border-b border-line py-2 text-sm"><span>{p.name} · {p.quantity.toLocaleString("fa-IR")} عدد</span><b>{money(p.revenue)}</b></p>):<Empty text="فروش محصولی ثبت نشده است"/>}</Card>
        <Card><h3 className="mb-3 font-semibold">عملکرد کدهای تخفیف</h3>{couponRows.length?couponRows.map(([code,value])=><p key={code} className="flex justify-between border-b border-line py-2 text-sm"><span>{code}</span><b>{money(value)}</b></p>):<Empty text="کد تخفیفی در این بازه استفاده نشده است"/>}</Card>
      </div>
      <Card><h3 className="mb-2 font-semibold">مشتریان سایت</h3><p className="text-lg font-bold">{report.uniqueCustomers.toLocaleString("fa-IR")}</p><p className="text-xs text-muted">تعداد مشتریان دارای حساب کاربری که در سفارش‌های این بازه خرید داشته‌اند؛ سفارش‌های مهمان در این شمارش نیستند.</p></Card>
      <p className="text-xs text-muted">این گزارش به‌صورت خلاصه در دیتابیس POS نگهداری می‌شود و با قطع ارتباط سایت، آخرین نسخه دریافت‌شده قابل مشاهده خواهد بود. برای گزارش به‌روز، همگام‌سازی را اجرا کنید.</p>
    </>}
  </div>;
}
