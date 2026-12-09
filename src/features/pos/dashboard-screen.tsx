import { useEffect, useMemo, useState } from "react";
import { Activity, Banknote, CalendarDays, ChartNoAxesCombined, CircleAlert, Eye, EyeOff, ShoppingBag, Users, Wallet } from "lucide-react";
import { Card, Empty, PageHeading } from "./bits";
import { money } from "@/lib/pos/model";
import { phpApi } from "@/lib/api/php-client";
import { tehranDate } from "@/lib/iranian-date";

type Summary={sales?:number;net_profit?:number;orders?:number;cancelled?:number;daily?:{date:string;sales:number}[];payments?:Record<string,number>;all_products?:{name:string;quantity:number;revenue:number}[];low_stock?:{name:string;stock:number;minStock:number;unit:string}[]};
const DASH_TO=tehranDate();
const DASH_FROM_7=tehranDate(Date.now()-6*86400000);
const DASH_FROM_30=tehranDate(Date.now()-29*86400000);
const EMPTY_DAILY: {date:string;sales:number}[]=[];
const num=(v:unknown)=>typeof v==="number"&&Number.isFinite(v)?v:0;
const dayLabel=(v:string)=>new Date(v+"T12:00:00").toLocaleDateString("fa-IR",{weekday:"short",day:"numeric"});
function Metric({label,value,detail,icon:Icon,tone=""}:{label:string;value:string;detail:string;icon:typeof Activity;tone?:string}){return <Card className={"dash-metric "+tone}><div className="flex items-center justify-between gap-3"><span className="text-sm text-muted">{label}</span><span className="dash-metric-icon"><Icon size={19}/></span></div><div className="mt-4 text-2xl font-extrabold tracking-tight tabular-nums">{value}</div><div className="mt-2 text-xs text-muted">{detail}</div></Card>}
export function DashboardScreen({numbersVisible,setNumbersVisible}:{numbersVisible:boolean;setNumbersVisible:(visible:boolean)=>void}){
 const [summary,setSummary]=useState<Summary|null>(null),[error,setError]=useState(""),[period,setPeriod]=useState<"7"|"30">("7");
  const privateNumber=(value:string)=>numbersVisible?value:"######";
 const from=period==="7"?DASH_FROM_7:DASH_FROM_30,to=DASH_TO;
 useEffect(()=>{let active=true;phpApi.getReportSummary(from,to).then(v=>{if(active){setSummary(v as Summary);setError("");}}).catch(e=>{if(active){setSummary(null);setError(e instanceof Error?e.message:"خطا در دریافت داده‌ها");}});return()=>{active=false;};},[from,to]);
 const daily=summary?.daily??EMPTY_DAILY,products=(summary?.all_products??[]).slice().sort((a,b)=>b.revenue-a.revenue).slice(0,5),low=summary?.low_stock??[];
 const sales=num(summary?.sales),orders=num(summary?.orders),profit=num(summary?.net_profit),average=orders?sales/orders:0;
 const payment=summary?.payments??{},payRows=[{name:"نقدی",v:num(payment.cash),c:"var(--color-chili)"},{name:"کارت‌خوان",v:num(payment.card),c:"var(--color-leaf)"},{name:"آنلاین",v:num(payment.online),c:"#aeb9b1"}],payTotal=payRows.reduce((a,b)=>a+b.v,0);
 const maxDaily=Math.max(1,...daily.map(d=>num(d.sales))),maxProduct=Math.max(1,...products.map(p=>num(p.revenue)));
 const pts=useMemo(()=>daily.map((d,i)=>({x:36+i*628/Math.max(1,daily.length-1),y:174-num(d.sales)/maxDaily*135,label:dayLabel(d.date)})),[daily,maxDaily]);
 const line=pts.map((p,i)=>(i?"L":"M")+p.x.toFixed(1)+" "+p.y.toFixed(1)).join(" "),area=pts.length?line+` L ${pts[pts.length-1].x} 190 L ${pts[0].x} 190 Z`:"";
 return <div className="pos-dashboard-screen space-y-4">
  <div className="flex flex-wrap items-start justify-between gap-3"><PageHeading title="داشبورد مدیریت" description="نمای زنده عملکرد فروش، درآمد و وضعیت کسب‌وکار" icon={<ChartNoAxesCombined size={21}/>}/><button type="button" onClick={()=>setNumbersVisible(!numbersVisible)} aria-pressed={numbersVisible} aria-label={numbersVisible?"پنهان‌کردن ارقام محرمانه":"نمایش ارقام محرمانه"} className="hidden shrink-0 items-center gap-2 rounded-xl border border-line bg-surface px-3 py-2 text-sm font-semibold text-ink shadow-sm transition hover:bg-soft focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-chili sm:inline-flex">{numbersVisible?<EyeOff size={17}/>:<Eye size={17}/>}<span>{numbersVisible?"پنهان‌کردن ارقام":"نمایش ارقام"}</span></button></div>
  {error?<div className="rounded-xl border border-warn/30 bg-warn/10 p-3 text-sm text-warn">اطلاعات داشبورد دریافت نشد: {error}</div>:null}
  <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
   <Metric label="فروش خالص" value={privateNumber(money(sales))} detail="مجموع سفارش‌های معتبر" icon={Banknote}/>
   <Metric label="سود خالص" value={privateNumber(money(profit))} detail="پس از کسر هزینه‌ها و بهای تمام‌شده" icon={Wallet} tone="forest"/>
   <Metric label="تعداد سفارش‌ها" value={privateNumber(orders.toLocaleString("fa-IR"))} detail={privateNumber(num(summary?.cancelled).toLocaleString("fa-IR"))+" سفارش لغوشده"} icon={ShoppingBag} tone="plain"/>
   <Metric label="میانگین هر سفارش" value={privateNumber(money(average))} detail="فروش خالص به‌ازای هر سفارش" icon={Users}/>
  </div>
  <div className="grid gap-4 xl:grid-cols-[minmax(0,1.7fr)_minmax(280px,.9fr)]">
   <Card className="dash-chart-card"><div className="flex flex-wrap items-center justify-between gap-3"><div><h3 className="font-bold">روند فروش</h3><p className="mt-1 text-xs text-muted">تغییرات فروش در بازه انتخابی</p></div><div className="flex flex-wrap items-center gap-2"><div className="dash-period" aria-label="بازه گزارش"><CalendarDays size={15}/><button type="button" className={period==="7"?"active":""} aria-pressed={period==="7"} onClick={()=>setPeriod("7")}>۷ روز</button><button type="button" className={period==="30"?"active":""} aria-pressed={period==="30"} onClick={()=>setPeriod("30")}>۳۰ روز</button></div><b className="dash-chart-total">{privateNumber(money(sales))}</b></div></div>
    {daily.length?<div className="dash-line-wrap" style={numbersVisible?undefined:{filter:"blur(8px)",pointerEvents:"none",userSelect:"none"}}><svg viewBox="0 0 700 220" role="img" aria-label="نمودار روند فروش" preserveAspectRatio="none">{[40,85,130,175].map(y=><line key={y} x1="30" x2="670" y1={y} y2={y} stroke="var(--color-line)" strokeDasharray="4 6"/>)}<defs><linearGradient id="dashArea" x1="0" x2="0" y1="0" y2="1"><stop offset="0%" stopColor="var(--color-leaf)" stopOpacity=".3"/><stop offset="100%" stopColor="var(--color-leaf)" stopOpacity="0"/></linearGradient></defs><path d={area} fill="url(#dashArea)"/><path d={line} fill="none" stroke="var(--color-chili)" strokeWidth="3.5" strokeLinecap="round" strokeLinejoin="round"/>{pts.map((p,i)=><g key={i}><circle cx={p.x} cy={p.y} r="5" fill="var(--color-surface)" stroke="var(--color-chili)" strokeWidth="3"/><text x={p.x} y="211" textAnchor="middle" fill="var(--color-muted)" fontSize="10">{p.label}</text></g>)}</svg></div>:<Empty text="در این بازه فروشی ثبت نشده است"/>}
   </Card>
   <Card className="dash-chart-card"><h3 className="font-bold">ترکیب روش‌های پرداخت</h3><p className="mt-1 text-xs text-muted">سهم هر روش از مبلغ پرداخت‌شده</p>
    {payTotal?<div className="dash-payment-layout"><div className="dash-donut" style={{background:`conic-gradient(var(--color-chili) 0 ${payRows[0].v/payTotal*100}%,var(--color-leaf) ${payRows[0].v/payTotal*100}% ${(payRows[0].v+payRows[1].v)/payTotal*100}%,#aeb9b1 ${(payRows[0].v+payRows[1].v)/payTotal*100}% 100%)`}}><div><b>{privateNumber(money(payTotal))}</b><span>کل پرداخت</span></div></div><div className="space-y-3">{payRows.map(p=><div key={p.name} className="flex items-center justify-between gap-2 text-sm"><span className="flex items-center gap-2"><i className="h-2.5 w-2.5 rounded-full" style={{background:p.c}}/>{p.name}</span><b>{privateNumber(Math.round(p.v/payTotal*100).toLocaleString("fa-IR"))}٪</b></div>)}</div></div>:<Empty text="اطلاعات پرداختی موجود نیست"/>}
   </Card>
  </div>
  <div className="grid gap-4 xl:grid-cols-[minmax(0,1.25fr)_minmax(280px,.75fr)]">
   <Card><h3 className="mb-1 font-bold">محصولات پرفروش</h3><p className="mb-4 text-xs text-muted">بر اساس درآمد ثبت‌شده</p>{products.length?<div className="space-y-4">{products.map((p,i)=><div key={p.name}><div className="mb-1.5 flex justify-between gap-3 text-sm"><span className="font-semibold">{i+1}. {p.name}</span><b>{privateNumber(money(p.revenue))}</b></div><div className="dash-product-track"><span style={{width:`${Math.max(2,p.revenue/maxProduct*100)}%`}}/></div><p className="mt-1 text-[11px] text-muted">{privateNumber(p.quantity.toLocaleString("fa-IR"))} عدد فروخته‌شده</p></div>)}</div>:<Empty text="هنوز فروشی ثبت نشده است"/>}</Card>
   <Card><div className="mb-4 flex items-center justify-between"><div><h3 className="font-bold">هشدارهای انبار</h3><p className="mt-1 text-xs text-muted">مواد اولیه زیر حد هشدار</p></div><CircleAlert size={19} className="text-muted"/></div>{low.length?<div className="space-y-2">{low.slice(0,6).map(x=><div key={x.name} className="flex items-center justify-between gap-3 rounded-xl bg-soft/60 px-3 py-2.5 text-sm"><span>{x.name}</span><b className="text-warn">{privateNumber(`${x.stock} / ${x.minStock}`)} {x.unit}</b></div>)}</div>:<div className="py-5 text-center text-sm text-muted"><Activity size={22} className="mx-auto mb-2 text-leaf"/>موردی زیر حد هشدار نیست</div>}</Card>
  </div>
 </div>;
}
