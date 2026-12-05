import { useEffect, useState } from "react";
import { Btn, Card, Field, inputCls } from "./bits";
import { phpApi } from "@/lib/api/php-client";

export function WooCommerceSettingsPanel() {
  const [url,setUrl]=useState("https://3food.ir");
  const [consumerKey,setConsumerKey]=useState("");
  const [consumerSecret,setConsumerSecret]=useState("");
  const [connected,setConnected]=useState(false);
  const [busy,setBusy]=useState(false);
  const [syncBusy,setSyncBusy]=useState(false);
  const [note,setNote]=useState("");
  useEffect(()=>{let alive=true;void phpApi.getWooCommerceSettings().then(r=>{if(alive){setConnected(r.connected);if(r.url)setUrl(r.url);}}).catch(()=>{});return()=>{alive=false;};},[]);
  async function save(){
    if(busy)return;setBusy(true);setNote("");
    try{await phpApi.saveWooCommerceSettings({url:url.trim(),consumerKey:consumerKey.trim(),consumerSecret:consumerSecret.trim()});setConnected(true);setConsumerKey("");setConsumerSecret("");setNote("اطلاعات اتصال به‌صورت رمزگذاری‌شده ذخیره شد.");}
    catch(e){setNote(e instanceof Error?e.message:"ذخیره اتصال انجام نشد.");}
    finally{setBusy(false);}
  }
  async function sync(){
    if(syncBusy)return;setSyncBusy(true);setNote("");
    try{const r=await phpApi.syncWooCommerceProducts();setNote(`همگام‌سازی انجام شد؛ ${r.created} محصول در سایت ساخته شد، ${r.updated} محصول به‌روزرسانی شد و ${r.imported} محصول از سایت وارد صندوق شد. موجودی مرجع: صندوق.`);}
    catch(e){setNote(e instanceof Error?e.message:"همگام‌سازی انجام نشد.");}
    finally{setSyncBusy(false);}
  }
  return <Card>
    <h3 className="font-semibold">اتصال محصولات WooCommerce</h3>
    <p className="mt-1 text-xs text-muted">اتصال امن به سایت 3Food؛ کلیدها فقط در سرور و با AES-256-GCM ذخیره می‌شوند. موجودی صندوق مرجع است و موجودی سایت به صندوق وارد نمی‌شود.</p>
    <p className="mt-2 text-sm" role="status">{connected?"اتصال تنظیم شده است":"اتصال هنوز تنظیم نشده است"}</p>
    <div className="mt-3 grid gap-3 sm:grid-cols-2">
      <Field label="آدرس سایت"><input className={inputCls} type="url" value={url} onChange={e=>setUrl(e.target.value)} placeholder="https://3food.ir"/></Field>
      <Field label="Consumer Key"><input className={inputCls} type="password" autoComplete="off" value={consumerKey} onChange={e=>setConsumerKey(e.target.value)}/></Field>
      <Field label="Consumer Secret"><input className={inputCls} type="password" autoComplete="new-password" value={consumerSecret} onChange={e=>setConsumerSecret(e.target.value)}/></Field>
    </div>
    <div className="mt-3 flex flex-wrap gap-2">
      <Btn onClick={()=>void save()} disabled={busy||!consumerKey.trim()||!consumerSecret.trim()}>{busy?"در حال ذخیره...":"ذخیره اتصال"}</Btn>
      <Btn tone="ghost" onClick={()=>void sync()} disabled={!connected||syncBusy}>{syncBusy?"در حال همگام‌سازی...":"همگام‌سازی محصولات"}</Btn>
    </div>
    {note?<p className="mt-2 text-sm" role="status">{note}</p>:null}
  </Card>;
}
