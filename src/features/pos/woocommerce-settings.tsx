import { useEffect, useMemo, useState } from "react";
import { Btn, Card, Field, inputCls } from "./bits";
import { phpApi } from "@/lib/api/php-client";

type WcVariation = { id:number; name:string; sku:string; price:string };
type WcProduct = { id:number; name:string; sku:string; type:string; price:string; variations:WcVariation[] };
type PosProduct = { id:string; name:string; sku:string; price:number };
type WcConflict = {pos:string;woocommerce:string;detectedAt:string};
type WcLink = {woocommerceProductId:number;woocommerceVariationId:number;posProductId:string;updatedAt:string;conflicts?:Record<string,WcConflict>};
type Catalog = { woocommerce:WcProduct[]; pos:PosProduct[]; links:Record<string,WcLink> };

const normalize=(value:string)=>value.toLocaleLowerCase("fa-IR").replace(/[\u200c\s\-_]+/g,"").trim();
function suggestion(remoteName:string,remoteSku:string,local:PosProduct[]){
  const sku=remoteSku.trim().toLowerCase();
  if(sku){const exact=local.find(p=>p.sku?.trim().toLowerCase()===sku);if(exact)return exact;}
  const name=normalize(remoteName);
  return local.find(p=>normalize(p.name)===name);
}

export function WooCommerceSettingsPanel() {
  const [url,setUrl]=useState("https://3food.ir");
  const [consumerKey,setConsumerKey]=useState("");
  const [consumerSecret,setConsumerSecret]=useState("");
  const [connected,setConnected]=useState(false);
  const [connectionChecking,setConnectionChecking]=useState(false);
  const [connectionCheckedAt,setConnectionCheckedAt]=useState<string|null>(null);
  const [connectionMessage,setConnectionMessage]=useState("");
  const [busy,setBusy]=useState(false);
  const [syncBusy,setSyncBusy]=useState(false);
  const [manualDirection,setManualDirection]=useState<"pos_to_woo"|"woo_to_pos">("pos_to_woo");
  const [catalogBusy,setCatalogBusy]=useState(false);
  const [catalog,setCatalog]=useState<Catalog|null>(null);
  const [search,setSearch]=useState("");
  const [selection,setSelection]=useState<Record<string,string>>({});
  const [note,setNote]=useState("");
  const [showKeyGuide,setShowKeyGuide]=useState(false);
  const [syncDirection,setSyncDirection]=useState<"woo_to_pos"|"pos_to_woo"|"both">("both");
  const [priceSource,setPriceSource]=useState<"pos"|"woocommerce">("pos");
  const [autoSync,setAutoSync]=useState(false);
  const [syncInterval,setSyncInterval]=useState(60);
  const [syncFields,setSyncFields]=useState<string[]>(["name","price"]);
  const [syncSettingsBusy,setSyncSettingsBusy]=useState(false);
  const [scheduledStatus,setScheduledStatus]=useState<{state:string;lastRunAt?:string;message?:string;result?:{updated?:number;pulled?:number;conflicts?:number}}|null>(null);
  async function checkConnection(){
    if(connectionChecking)return;
    setConnectionChecking(true);setConnectionMessage("");
    try{
      const r=await phpApi.checkWooCommerceConnection();
      setConnected(!!r.connected);
      setConnectionCheckedAt(r.lastCheckedAt||new Date().toISOString());
      setConnectionMessage(r.message|| (r.connected?"اتصال برقرار است.":"اتصال نیاز به بررسی دارد."));
    }catch(e){
      setConnected(false);setConnectionCheckedAt(new Date().toISOString());
      setConnectionMessage(e instanceof Error?e.message:"بررسی اتصال ناموفق بود.");
    }finally{setConnectionChecking(false);}
  }
  useEffect(()=>{let alive=true;void phpApi.getWooCommerceSettings().then(r=>{if(alive){setConnected(!!r.connected);if(r.url)setUrl(r.url);setConnectionCheckedAt(r.lastCheckedAt||null);setConnectionMessage(r.connectionMessage||(r.connectionState==="unchecked"?"اطلاعات اتصال ذخیره شده؛ برای تأیید اولیه، بررسی اتصال را اجرا کنید.":r.connected?"اتصال قبلاً تأیید شده است.":"هنوز اتصال تأیید نشده است."));}}).catch(e=>{if(alive){setConnected(false);setConnectionMessage(e instanceof Error?e.message:"دریافت وضعیت اتصال ناموفق بود.");}});void phpApi.getWooCommerceSyncSettings().then(r=>{if(alive){setSyncDirection(r.settings.direction);setPriceSource(r.settings.priceSource||"pos");setAutoSync(r.settings.autoEnabled);setSyncInterval(r.settings.intervalMinutes);setSyncFields(r.settings.syncFields);}}).catch(()=>{});void phpApi.getWooCommerceSyncStatus().then(r=>{if(alive)setScheduledStatus(r.status);}).catch(()=>{});return()=>{alive=false;};},[]);
  async function save(){
    if(busy)return;setBusy(true);setNote("");
    try{await phpApi.saveWooCommerceSettings({url:url.trim(),consumerKey:consumerKey.trim(),consumerSecret:consumerSecret.trim()});setConsumerKey("");setConsumerSecret("");setNote("اطلاعات اتصال ذخیره شد؛ یک‌بار دسترسی واقعی سایت بررسی می‌شود...");await checkConnection();}
    catch(e){setNote(e instanceof Error?e.message:"ذخیره اتصال انجام نشد.");}
    finally{setBusy(false);}
  }
  async function saveSyncSettings(){
    if(syncSettingsBusy)return;setSyncSettingsBusy(true);setNote("");
    try{const r=await phpApi.saveWooCommerceSyncSettings({direction:syncDirection,priceSource,autoEnabled:autoSync,intervalMinutes:syncInterval,syncFields});setNote(r.note||"تنظیمات همگام‌سازی ذخیره شد.");}
    catch(e){setNote(e instanceof Error?e.message:"ذخیره تنظیمات همگام‌سازی انجام نشد.");}
    finally{setSyncSettingsBusy(false);}
  }
  async function loadCatalog(){
    if(catalogBusy)return;setCatalogBusy(true);setNote("");
    try{const r=await phpApi.getWooCommerceCatalog();setCatalog({woocommerce:r.woocommerce,pos:r.pos,links:r.links});setNote("فهرست محصولات سایت و صندوق دریافت شد.");}
    catch(e){setNote(e instanceof Error?e.message:"دریافت محصولات انجام نشد.");}
    finally{setCatalogBusy(false);}
  }
  async function sync(){
    if(syncBusy)return;setSyncBusy(true);setNote("");
    try{const r=await phpApi.syncWooCommerceProducts(manualDirection);await phpApi.getWooCommerceSyncStatus().then(v=>setScheduledStatus(v.status));await loadCatalog();setNote(manualDirection==="pos_to_woo"?`ارسال دستی تمام شد؛ ${r.verified??r.updated} مورد پس از خواندن مجدد از سایت تأیید شد و ${r.failed??0} مورد خطا داشت.`:`دریافت دستی از سایت به صندوق انجام شد؛ ${r.pulled} محصول/تغییر در صندوق به‌روزرسانی شد.`);}
    catch(e){setNote(e instanceof Error?e.message:"همگام‌سازی انجام نشد.");}
    finally{setSyncBusy(false);}
  }
  async function resolveConflict(linkKey:string,field:"name"|"price",choice:"pos"|"woocommerce"){
    try{
      await phpApi.resolveWooCommerceConflict({linkKey,field,choice});
      setNote(`تعارض ${field==="name"?"نام":"قیمت"} بر اساس انتخاب شما حل شد.`);
      await loadCatalog();
    }catch(e){setNote(e instanceof Error?e.message:"حل تعارض انجام نشد.");}
  }
  async function link(remote:WcProduct,variationId:number,key:string){
    const posProductId=selection[key]||suggestion(remote.name,remote.sku,catalog?.pos||[])?.id||"";
    if(!posProductId){setNote("ابتدا محصول متناظر صندوق را انتخاب کنید.");return;}
    try{
      await phpApi.saveWooCommerceProductLink({woocommerceProductId:remote.id,woocommerceVariationId:variationId,posProductId});
      setNote("اتصال محصول ذخیره شد.");
      await loadCatalog();
    }catch(e){setNote(e instanceof Error?e.message:"ثبت اتصال انجام نشد.");}
  }
  const visible=(catalog?.woocommerce||[]).filter(p=>!search.trim()||normalize(p.name).includes(normalize(search))||p.sku.toLowerCase().includes(search.trim().toLowerCase()));
  const linkedCount=useMemo(()=>Object.keys(catalog?.links||{}).length,[catalog]);
  return <Card className="pos-woocommerce-settings-screen">
    <h3 className="font-semibold">اتصال محصولات WooCommerce</h3>
    <p className="mt-1 text-xs text-muted">محصولات سایت را به‌صورت دستی به صندوق متصل کنید. پیشنهاد خودکار بر اساس SKU و نام فقط پیشنهاد می‌دهد و بدون تأیید شما اتصال ثبت نمی‌کند. موجودی همیشه از صندوق مدیریت می‌شود.</p>
    <div className="mt-3 rounded-xl border border-line p-3">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div><p className="text-sm font-semibold">راهنمای دریافت کلیدهای اتصال</p><p className="text-xs text-muted">کلیدها باید از پیشخوان وردپرس سایت اصلی 3food.ir ساخته شوند.</p></div>
        <Btn tone="ghost" onClick={()=>setShowKeyGuide(v=>!v)}>{showKeyGuide?"بستن راهنما":"مشاهده راهنما"}</Btn>
      </div>
      {showKeyGuide?<div className="mt-3 space-y-3 text-sm">
        <ol className="list-decimal space-y-2 pr-5">
          <li>وارد پیشخوان وردپرس سایت اصلی شوید؛ نه زیردامنه صندوق.</li>
          <li>از منوی ووکامرس وارد «پیکربندی» شوید.</li>
          <li>تب «پیشرفته» و سپس بخش «REST API» را باز کنید.</li>
          <li>«افزودن کلید» را بزنید؛ توضیحی مانند «PersiaCoder POS» وارد کنید و یک کاربر مدیر را انتخاب کنید.</li>
          <li>مجوز دسترسی را روی «خواندن/نوشتن (Read/Write)» بگذارید و کلید را بسازید.</li>
          <li>Consumer Key و Consumer Secret را کپی کرده و در فیلدهای همین صفحه وارد کنید.</li>
        </ol>
        <a className="inline-flex items-center rounded-lg border border-line px-3 py-2 font-medium underline" href={`${url.replace(/\/$/, "")}/wp-admin/admin.php?page=wc-settings&tab=advanced&section=keys`} target="_blank" rel="noopener noreferrer">رفتن به صفحه کلیدهای REST API در وردپرس</a>
        <p className="text-xs text-muted">آدرس بالا بر اساس آدرس سایت واردشده ساخته می‌شود. کلید مخفی معمولاً فقط هنگام ساخت نمایش داده می‌شود؛ هر دو مقدار را همان موقع کپی کنید. این اطلاعات را برای کسی ارسال نکنید.</p>
      </div>:null}
    </div>
    <div className="mt-3 rounded-xl border border-line p-3" aria-live="polite">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="flex items-center gap-2">
          <span className={`inline-block h-2.5 w-2.5 rounded-full ${connected?"bg-emerald-500":"bg-red-500"}`}/>
          <strong className="text-sm">{connected?"اتصال برقرار است":"اتصال برقرار نیست"}</strong>
          <span className={`rounded-full px-2 py-1 text-xs ${connected?"bg-emerald-500/10 text-emerald-700":"bg-red-500/10 text-red-700"}`}>{connected?"Connected":"Disconnected"}</span>
        </div>
        <Btn tone="ghost" onClick={()=>void checkConnection()} disabled={connectionChecking}>{connectionChecking?"در حال بررسی...":"بررسی اتصال"}</Btn>
      </div>
      <p className="mt-2 text-xs text-muted">{connectionMessage||"برای بررسی دسترسی واقعی سایت، دکمه بررسی اتصال را بزنید."}</p>
      {connectionCheckedAt?<p className="mt-1 text-xs text-muted">آخرین بررسی: {new Date(connectionCheckedAt).toLocaleString("fa-IR")}</p>:null}
      <p className="mt-1 text-xs text-muted">بررسی واقعی فقط هنگام تأیید اولیه یا پس از تغییر آدرس و کلیدها انجام می‌شود. در استفاده‌های بعدی، وضعیت ذخیره‌شده خوانده می‌شود و درخواست آزمایشی تکرار نمی‌شود.</p>
    </div>
    <div className="mt-3 grid gap-3 sm:grid-cols-2">
      <Field label="آدرس سایت"><input className={inputCls} type="url" value={url} onChange={e=>setUrl(e.target.value)} placeholder="https://3food.ir"/></Field>
      <Field label="Consumer Key"><input className={inputCls} type="password" autoComplete="off" value={consumerKey} onChange={e=>setConsumerKey(e.target.value)}/></Field>
      <Field label="Consumer Secret"><input className={inputCls} type="password" autoComplete="new-password" value={consumerSecret} onChange={e=>setConsumerSecret(e.target.value)}/></Field>
    </div>
    <div className="mt-4 rounded-xl border border-line p-3">
      <h4 className="font-semibold">تنظیمات همگام‌سازی محصولات</h4>
      <p className="mt-1 text-xs text-muted">این انتخاب مشخص می‌کند تغییرات نام و قیمت از کدام طرف پذیرفته و منتقل شوند. موجودی انبار تنظیم جداگانه‌ای دارد.</p>
      <div className="mt-3 rounded-lg border border-line p-3">
        <p className="text-sm font-semibold">مرجع قطعی قیمت محصولات</p>
        <p className="mt-1 text-xs text-muted">قیمت سایت همیشه از این منبع گرفته می‌شود؛ مستقل از جهت همگام‌سازی نام و سایر اطلاعات.</p>
        <div className="mt-2 flex flex-wrap gap-3 text-sm">
          <label className="flex items-center gap-2"><input type="radio" name="wc-price-source" checked={priceSource==="pos"} onChange={()=>setPriceSource("pos")}/> صندوق مرجع قیمت باشد</label>
          <label className="flex items-center gap-2"><input type="radio" name="wc-price-source" checked={priceSource==="woocommerce"} onChange={()=>setPriceSource("woocommerce")}/> سایت مرجع قیمت باشد</label>
        </div>
        <p className="mt-2 text-xs text-muted">{priceSource==="pos"?"با ذخیره تنظیمات، قیمت محصولات متصل از صندوق به سایت ارسال و تأیید می‌شود؛ هر تغییر بعدی قیمت هم بلافاصله ارسال خواهد شد.":"با ذخیره تنظیمات، قیمت سایت مرجع می‌شود و در همگام‌سازی بعدی به صندوق منتقل خواهد شد."}</p>
      </div>
      <div className="mt-3 grid gap-2 sm:grid-cols-3 text-sm">
        <label className="flex items-start gap-2 rounded-lg border border-line p-2"><input className="mt-1" type="radio" name="wc-direction" checked={syncDirection==="pos_to_woo"} onChange={()=>setSyncDirection("pos_to_woo")}/><span><b>صندوق مرجع باشد</b><span className="block text-xs text-muted">تغییر نام و قیمت در صندوق به سایت منتقل می‌شود؛ تغییر سایت به صندوق برنمی‌گردد.</span></span></label>
        <label className="flex items-start gap-2 rounded-lg border border-line p-2"><input className="mt-1" type="radio" name="wc-direction" checked={syncDirection==="woo_to_pos"} onChange={()=>setSyncDirection("woo_to_pos")}/><span><b>سایت مرجع باشد</b><span className="block text-xs text-muted">تغییر نام و قیمت در سایت به صندوق منتقل می‌شود؛ تغییر صندوق به سایت برنمی‌گردد.</span></span></label>
        <label className="flex items-start gap-2 rounded-lg border border-line p-2"><input className="mt-1" type="radio" name="wc-direction" checked={syncDirection==="both"} onChange={()=>setSyncDirection("both")}/><span><b>همگام‌سازی دوطرفه</b><span className="block text-xs text-muted">تغییر هر طرف به طرف دیگر منتقل می‌شود؛ تغییر هم‌زمان و متفاوت برای تصمیم مدیر متوقف می‌شود.</span></span></label>
      </div>
      <div className="mt-3 flex flex-wrap items-center gap-3 text-sm">
        <label className="flex items-center gap-2"><input type="checkbox" checked={autoSync} onChange={e=>setAutoSync(e.target.checked)}/> فعال‌سازی همگام‌سازی خودکار</label>
        <label className="flex items-center gap-2">فاصله اجرا (دقیقه)
          <select className={inputCls+" max-w-28"} value={syncInterval} onChange={e=>setSyncInterval(Number(e.target.value))}>
            {[15,30,60,120,360,720,1440].map(v=><option key={v} value={v}>{v}</option>)}
          </select>
        </label>
      </div>
      <div className="mt-3">
        <p className="text-sm font-medium">فیلدهای قابل همگام‌سازی (در حال حاضر)</p>
        <div className="mt-2 grid grid-cols-2 gap-2 text-sm sm:grid-cols-3">
          {([["name","نام"],["price","قیمت"]] as const).map(([key,label])=><label key={key} className="flex items-center gap-2"><input type="checkbox" checked={syncFields.includes(key)} onChange={e=>setSyncFields(v=>e.target.checked?[...v,key]:v.filter(x=>x!==key))}/>{label}</label>)}
        </div>
      </div>
      <div className="mt-3 rounded-lg border border-amber-500/40 bg-amber-500/5 p-3 text-xs"><b>نکته درباره همگام‌سازی</b><p className="mt-1">قیمت محصولات متصل با انتخاب مرجع قیمت، هنگام ذخیره تنظیمات و هر بار ذخیره قیمت محصول به‌صورت فوری همگام می‌شود. اجرای زمان‌بندی‌شده برای سایر فیلدها و دریافت‌های دوره‌ای همچنان به Cron هاست وابسته است.</p></div>
      <p className="mt-2 text-xs text-muted">در حال حاضر فقط نام و قیمت همگام می‌شوند. موجودی باید مطابق تنظیمات انبار صندوق مدیریت شود.</p>
      <div className="mt-3 rounded-lg border border-line p-3 text-xs" aria-live="polite">
        <b>وضعیت آخرین اجرای خودکار</b>
        <p className="mt-1">{scheduledStatus?scheduledStatus.message|| (scheduledStatus.state==="success"?"آخرین اجرا موفق بود.":"آخرین اجرا ناموفق بود."):"هنوز اجرای زمان‌بندی‌شده‌ای ثبت نشده است."}</p>
        {scheduledStatus?.lastRunAt?<p className="mt-1 text-muted">زمان آخرین اجرا: {new Date(scheduledStatus.lastRunAt).toLocaleString("fa-IR")}</p>:null}
        {scheduledStatus?.result?<p className="mt-1 text-muted">ارسال به سایت: {scheduledStatus.result.updated??0} | دریافت از سایت: {scheduledStatus.result.pulled??0} | تعارض: {scheduledStatus.result.conflicts??0}</p>:null}
      </div>
      <p className="mt-2 text-xs text-muted">برای فعال‌سازی روی cPanel، فایل cron/woocommerce-sync.php داخل بسته آپدیت را با PHP CLI هر ۵ دقیقه اجرا کنید. فاصله انتخابی شما داخل برنامه رعایت می‌شود.</p>
      <div className="mt-3"><Btn onClick={()=>void saveSyncSettings()} disabled={syncSettingsBusy||!syncFields.length}>{syncSettingsBusy?"در حال ذخیره...":"ذخیره تنظیمات همگام‌سازی"}</Btn></div>
    </div>
    <div className="mt-3 flex flex-wrap items-end gap-2">
      <Btn onClick={()=>void save()} disabled={busy||!consumerKey.trim()||!consumerSecret.trim()}>{busy?"در حال ذخیره...":"ذخیره اتصال"}</Btn>
      <label className="min-w-[220px] flex-1 text-xs font-medium text-muted">جهت اجرای دستی
        <select className={inputCls+" mt-1"} value={manualDirection} onChange={e=>setManualDirection(e.target.value as "pos_to_woo"|"woo_to_pos")}>
          <option value="pos_to_woo">ارسال اطلاعات صندوق به سایت</option>
          <option value="woo_to_pos">دریافت اطلاعات سایت در صندوق</option>
        </select>
      </label>
      <Btn tone="ghost" onClick={()=>void sync()} disabled={!connected||syncBusy||!syncFields.length}>{syncBusy?"در حال همگام‌سازی...":"اجرای همگام‌سازی دستی"}</Btn>
      <Btn tone="ghost" onClick={()=>void loadCatalog()} disabled={!connected||catalogBusy}>{catalogBusy?"در حال دریافت...":"مدیریت اتصال محصولات"}</Btn>
    </div>
    <p className="mt-2 text-xs text-muted">جهت دستی مستقل از مرجع همگام‌سازی خودکار است و فقط فیلدهای انتخاب‌شده (نام و قیمت) را روی محصولات متصل‌شده اعمال می‌کند؛ موجودی انبار در این عملیات تغییر نمی‌کند.</p>
    {catalog?<>
      <div className="mt-5 flex flex-wrap items-center justify-between gap-2">
        <h4 className="font-semibold">اتصال دستی و پیشنهاد اتصال</h4>
        <span className="text-xs text-muted">{linkedCount.toLocaleString("fa-IR")} اتصال ثبت‌شده</span>
      </div>
      <input className={inputCls+" mt-2 w-full"} value={search} onChange={e=>setSearch(e.target.value)} placeholder="جستجوی محصول سایت یا SKU..."/>
      <div className="mt-3 space-y-3">
        {visible.map(remote=>{
          const parentKey=remote.id+":0";
          const parentLink=catalog.links[parentKey];
          const suggested=suggestion(remote.name,remote.sku,catalog.pos);
          return <section key={remote.id} className="rounded-xl border border-line p-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div><p className="font-semibold">{remote.name}</p><p className="text-xs text-muted">شناسه سایت: {remote.id} · {remote.type==="variable"?"محصول متغیر":"محصول ساده"}{remote.sku?" · SKU: "+remote.sku:""}</p></div>
              {remote.type==="variable"?<span className="text-xs text-muted">محصول مادر؛ اتصال قیمت لازم ندارد</span>:<span className="text-xs text-muted">{parentLink?"متصل به صندوق":"بدون اتصال"}</span>}
            </div>
            {remote.type!=="variable"?<>
              <div className="mt-2 grid gap-2 sm:grid-cols-[1fr_auto]">
                <select className={inputCls} value={selection[parentKey]??parentLink?.posProductId??suggested?.id??""} onChange={e=>setSelection(s=>({...s,[parentKey]:e.target.value}))}>
                  <option value="">انتخاب محصول صندوق...</option>
                  {catalog.pos.map(p=><option key={p.id} value={p.id}>{p.name} · {p.price.toLocaleString("fa-IR")} تومان{p.sku?" · "+p.sku:""}</option>)}
                </select>
                <Btn onClick={()=>void link(remote,0,parentKey)}>{parentLink?"تغییر اتصال":"اتصال به صندوق"}</Btn>
              </div>
              {suggested&&!parentLink?<p className="mt-1 text-xs text-muted">پیشنهاد سیستم: {suggested.name} — برای ثبت اتصال، دکمه را بزنید.</p>:null}
            </>:null}
            {remote.type==="variable"?<div className="mt-3 space-y-2 border-t border-line pt-3">
              <p className="text-sm font-semibold">وضعیت اتصال متغیرها</p>
              {remote.variations.map(v=>{
                const key=remote.id+":"+v.id;
                const current=catalog.links[key];
                const guess=suggestion(v.name,v.sku,catalog.pos);
                return <div key={v.id} className="grid gap-2 rounded-lg bg-soft p-2 sm:grid-cols-[1fr_1fr_auto] sm:items-center">
                  <div>
                    <p className="text-sm font-semibold">{v.name}</p>
                    <p className="text-xs text-muted">شناسه متغیر: {v.id}{v.sku?" · SKU: "+v.sku:""} · قیمت سایت: {v.price||"ثبت‌نشده"} تومان</p>
                    <p className={current?"mt-1 text-xs text-emerald-700":"mt-1 text-xs text-amber-700"}>{current?"متصل به صندوق: "+(catalog.pos.find(p=>p.id===current.posProductId)?.name||current.posProductId):"این متغیر هنوز به محصولی در صندوق متصل نیست"}</p>
                  </div>
                  <select className={inputCls} value={selection[key]??current?.posProductId??guess?.id??""} onChange={e=>setSelection(s=>({...s,[key]:e.target.value}))}>
                    <option value="">انتخاب محصول صندوق...</option>
                    {catalog.pos.map(p=><option key={p.id} value={p.id}>{p.name} · {p.price.toLocaleString("fa-IR")} تومان</option>)}
                  </select>
                  <Btn onClick={()=>void link(remote,v.id,key)} disabled={!!current&&(!selection[key]||selection[key]===current.posProductId)}>{current?(selection[key]&&selection[key]!==current.posProductId?"ذخیره تغییر اتصال":"متصل است ✓"):"اتصال به صندوق"}</Btn>
                </div>;
              })}
            </div>:null}
          </section>;
        })}
        {!visible.length?<p className="text-sm text-muted">محصولی با این جستجو پیدا نشد.</p>:null}
      </div>
    </>:null}
    {catalog&&Object.entries(catalog.links).some(([,l])=>Object.keys(l.conflicts||{}).length>0)?<div className="mt-5 rounded-xl border border-amber-500/40 p-3">
      <h4 className="font-semibold">تعارض‌های نام و قیمت</h4>
      <p className="mt-1 text-xs text-muted">در صورت تغییر هم‌زمان یک فیلد در سایت و صندوق، هیچ‌کدام خودکار بازنویسی نشده‌اند. منبع نهایی را انتخاب کنید.</p>
      <div className="mt-3 space-y-3">
        {Object.entries(catalog.links).flatMap(([key,l])=>Object.entries(l.conflicts||{}).map(([field,conflict])=>({key,l,field:field as "name"|"price",conflict}))).map(({key,l,field,conflict})=><div key={key+field} className="rounded-lg bg-soft p-3">
          <p className="text-sm font-semibold">{catalog.pos.find(p=>p.id===l.posProductId)?.name||l.posProductId} · {field==="name"?"تعارض نام":"تعارض قیمت"}</p>
          <div className="mt-2 grid gap-2 sm:grid-cols-2">
            <div className="text-xs"><span className="text-muted">صندوق:</span> {conflict.pos}</div>
            <div className="text-xs"><span className="text-muted">سایت:</span> {conflict.woocommerce}</div>
          </div>
          <div className="mt-2 flex flex-wrap gap-2">
            <Btn tone="ghost" onClick={()=>void resolveConflict(key,field,"pos")}>انتخاب مقدار صندوق</Btn>
            <Btn tone="ghost" onClick={()=>void resolveConflict(key,field,"woocommerce")}>انتخاب مقدار سایت</Btn>
          </div>
        </div>)}
      </div>
    </div>:null}
    {note?<p className="mt-3 text-sm" role="status">{note}</p>:null}
  </Card>;
}
