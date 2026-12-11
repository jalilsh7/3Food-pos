import { useEffect, useState } from "react";
import { Btn, Card, Field, inputCls } from "./bits";
import { phpApi, type PaymentTerminal, type TerminalAgent } from "@/lib/api/php-client";
import { uid } from "@/lib/pos/model";
import { TerminalConnectionGuide } from "./terminal-connection-guide";

export function TerminalSettingsPanel() {
  const [agents,setAgents]=useState<TerminalAgent[]>([]);
  const [terminals,setTerminals]=useState<PaymentTerminal[]>([]);
  const [agentName,setAgentName]=useState("صندوق اصلی");
  const [newToken,setNewToken]=useState("");
  const [newTokenAgentName,setNewTokenAgentName]=useState("");
  const [agentId,setAgentId]=useState("");
  const [localKey,setLocalKey]=useState("terminal-1");
  const [terminalName,setTerminalName]=useState("کارتخوان اصلی");
  const [provider,setProvider]=useState("unknown");
  const [model,setModel]=useState("");
  const [driverCode,setDriverCode]=useState("unconfigured");
  const [host,setHost]=useState("192.168.1.100");
  const [port,setPort]=useState("1197");
  const [connection,setConnection]=useState<"lan"|"wifi">("lan");
  const [connectionMode,setConnectionMode]=useState<"lan_ssp1126"|"central_pcpos">("lan_ssp1126");
  const [isDefault,setIsDefault]=useState(false);
  const [editingTerminalId,setEditingTerminalId]=useState<string|null>(null);
  const [busy,setBusy]=useState(false);
  const [note,setNote]=useState("");
  const [healthChecks,setHealthChecks]=useState<Record<string,{state:"checking"|"connected"|"offline";latencyMs?:number;version?:string;message?:string}>>({});
  const [terminalChecks,setTerminalChecks]=useState<Record<string,{state:"checking"|"connected"|"offline";latencyMs?:number;message?:string}>>({});
  async function refresh(){
    const [a,t]=await Promise.all([phpApi.listTerminalAgents(),phpApi.listTerminals()]);
    setAgents(a.items);setTerminals(t.items);
    if(!agentId&&a.items[0])setAgentId(a.items[0].id);
  }
  useEffect(()=>{let active=true;void Promise.all([phpApi.listTerminalAgents(),phpApi.listTerminals()]).then(([a,t])=>{if(!active)return;setAgents(a.items);setTerminals(t.items);if(a.items[0])setAgentId(a.items[0].id);}).catch(e=>{if(active)setNote(e instanceof Error?e.message:"دریافت تنظیمات کارتخوان انجام نشد");});return()=>{active=false;};},[]);

  async function testAgentConnection(id:string){
    setHealthChecks(current=>({...current,[id]:{state:"checking"}}));
    const started=performance.now();
    const controller=new AbortController();
    const timeout=window.setTimeout(()=>controller.abort(),3500);
    try{
      const response=await fetch("http://127.0.0.1:17845/health",{method:"GET",mode:"cors",cache:"no-store",credentials:"omit",signal:controller.signal});
      if(!response.ok)throw new Error(`پاسخ HTTP ${response.status}`);
      const result=await response.json() as {ok?:boolean;version?:string;service?:string};
      if(result.ok!==true||result.service!=="3food-terminal-agent"||typeof result.version!=="string")throw new Error("پاسخ سلامت Agent معتبر نیست");
      setHealthChecks(current=>({...current,[id]:{state:"connected",latencyMs:Math.round(performance.now()-started),version:result.version}}));
    }catch(error){
      setHealthChecks(current=>({...current,[id]:{state:"offline",message:error instanceof Error?(error.name==="AbortError"?"مهلت پاسخ Agent تمام شد":error.message):"Agent در این کامپیوتر پاسخ نداد"}}));
    }finally{window.clearTimeout(timeout);}
  }

  async function testTerminalNetwork(t:PaymentTerminal){
    const id=t.id;
    setTerminalChecks(current=>({...current,[id]:{state:"checking"}}));
    const controller=new AbortController();
    const timeout=window.setTimeout(()=>controller.abort(),4500);
    try{
      if(t.connection_mode==="central_pcpos"||t.connectionMode==="central_pcpos")throw new Error("تست TCP فقط برای اتصال مستقیم LAN/SSP1126 است");
      if(!t.host||!t.port)throw new Error("IP یا پورت کارتخوان در تنظیمات ثبت نشده است");
      const response=await fetch("http://127.0.0.1:17845/terminal-test",{
        method:"POST",mode:"cors",cache:"no-store",credentials:"omit",
        headers:{"Content-Type":"application/json"},
        body:JSON.stringify({host:t.host,port:t.port}),signal:controller.signal
      });
      const result=await response.json() as {ok?:boolean;latencyMs?:number;message?:string;code?:string};
      if(!response.ok||result.ok!==true)throw new Error(result.message??result.code??`پاسخ HTTP ${response.status}`);
      setTerminalChecks(current=>({...current,[id]:{state:"connected",latencyMs:result.latencyMs,message:result.message??"اتصال TCP برقرار شد"}}));
    }catch(error){
      setTerminalChecks(current=>({...current,[id]:{state:"offline",message:error instanceof Error?(error.name==="AbortError"?"مهلت پاسخ Agent تمام شد":error.message):"تست شبکه ناموفق بود"}}));
    }finally{window.clearTimeout(timeout);}
  }

  async function createAgent(){
    setBusy(true);setNote("");setNewToken("");
    try{const result=await phpApi.createTerminalAgent(agentName.trim());setNewToken(result.token);setNewTokenAgentName(result.agent.name);await refresh();setAgentId(result.agent.id);setNote("عامل محلی ساخته شد. کلید اتصال فقط همین یک‌بار نمایش داده می‌شود.");}
    catch(e){setNote(e instanceof Error?e.message:"ساخت عامل محلی انجام نشد");}finally{setBusy(false);}
  }
  async function rotateAgentToken(id:string,name:string){
    if(!window.confirm(`برای «${name}» کلید تازه صادر شود؟ کلید قبلی بلافاصله باطل می‌شود و باید کلید جدید را در رابط ویندوزی وارد کنید.`))return;
    setBusy(true);setNote("");setNewToken("");
    try{
      const result=await phpApi.rotateTerminalAgentToken(id);
      setNewToken(result.token);setNewTokenAgentName(result.agent.name);
      setNote("کلید جدید صادر شد؛ کلید قبلی دیگر معتبر نیست. همین کلید را در رابط ویندوزی وارد کنید.");
    }catch(e){setNote(e instanceof Error?e.message:"صدور مجدد کلید اتصال انجام نشد");}
    finally{setBusy(false);}
  }
  function startEdit(t:PaymentTerminal){
    setEditingTerminalId(t.id);
    setAgentId(t.agent_id??t.agentId??"");
    setLocalKey(t.local_terminal_key??"terminal-1");
    setTerminalName(t.name);
    setProvider(t.provider_code??t.providerCode??"unknown");
    setModel(t.model_name??t.modelName??"");
    setDriverCode(t.driver_code??t.driverCode??"unconfigured");
    setHost(t.host??"");
    setPort(t.port==null?"":String(t.port));
    setConnection(t.connection_type??t.connectionType??"lan");
    setConnectionMode(t.connection_mode??t.connectionMode??"lan_ssp1126");
    setIsDefault(Boolean(t.is_default??t.isDefault));
    setNote("ویرایش کارتخوان انتخاب‌شده؛ تا زمان ذخیره، تغییری در تنظیمات سرور ایجاد نمی‌شود.");
  }
  function cancelEdit(){
    setEditingTerminalId(null);setTerminalName("کارتخوان اصلی");setLocalKey("terminal-1");
    setProvider("unknown");setModel("");setDriverCode("unconfigured");setHost("192.168.1.100");
    setPort("1197");setConnection("lan");setConnectionMode("lan_ssp1126");setIsDefault(false);
    setNote("ویرایش لغو شد.");
  }
  async function saveTerminal(){
    setBusy(true);setNote("");
    try{
      if(!agentId)throw new Error("ابتدا یک کامپیوتر صندوق تعریف کنید.");
      await phpApi.saveTerminal({id:editingTerminalId??uid("pt"),agentId,localTerminalKey:localKey.trim(),name:terminalName.trim(),providerCode:provider,modelName:model.trim(),driverCode:driverCode.trim()||"unconfigured",connectionType:connection,connectionMode,host:connectionMode==="lan_ssp1126"?host.trim():undefined,port:connectionMode==="lan_ssp1126"?Number(port):undefined,enabled:true,isDefault:isDefault||terminals.length===0});
      await refresh();setEditingTerminalId(null);setNote("مشخصات کارتخوان ذخیره شد. تا نصب درایور تأییدشده، پرداخت واقعی غیرفعال می‌ماند.");
    }catch(e){setNote(e instanceof Error?e.message:"ذخیره کارتخوان انجام نشد");}finally{setBusy(false);}
  }
  async function disableAgent(id:string){if(!window.confirm("عامل محلی غیرفعال شود؟ دستگاه‌های متصل به آن دیگر پرداخت نمی‌پذیرند."))return;setBusy(true);try{await phpApi.disableTerminalAgent(id);await refresh();}catch(e){setNote(e instanceof Error?e.message:"غیرفعال‌سازی انجام نشد");}finally{setBusy(false);}}
  async function disableTerminal(id:string){if(!window.confirm("این کارتخوان غیرفعال شود؟"))return;setBusy(true);try{await phpApi.disableTerminal(id);await refresh();}catch(e){setNote(e instanceof Error?e.message:"غیرفعال‌سازی انجام نشد");}finally{setBusy(false);}}
  return <><Card className="pos-terminal-settings-screen space-y-4">
    <div><h3 className="font-semibold">مدیریت کارتخوان‌های بانکی</h3><p className="mt-1 text-xs leading-6 text-muted">اتصال شبکه‌ای چندکارتخوان از طریق عامل محلی صندوق طراحی شده است. ابتدا کامپیوتری که به شبکه کارتخوان دسترسی دارد ثبت می‌شود. اتصال شبکه TCP به IP و پورت کارتخوان را بررسی می‌کند؛ این تست فقط باز بودن سوکت را می‌سنجد و فرمان SSP1126 یا پرداخت ارسال نمی‌کند.</p></div>
    <div className="rounded-xl border border-line bg-bg p-3 space-y-3">
      <div className="flex items-center justify-between gap-2"><p className="text-sm font-semibold">۱. ثبت کامپیوتر صندوق</p><Btn tone="ghost" onClick={()=>void refresh()} disabled={busy}>به‌روزرسانی وضعیت</Btn></div>
      <div className="flex flex-col gap-2 sm:flex-row"><input className={inputCls+" flex-1"} aria-label="نام کامپیوتر صندوق" value={agentName} onChange={e=>setAgentName(e.target.value)} placeholder="نام کامپیوتر صندوق"/><Btn onClick={()=>void createAgent()} disabled={busy||!agentName.trim()}>ساخت عامل محلی</Btn></div>
      {newToken?<div className="space-y-2 rounded-lg border border-warn bg-warn-bg p-3"><p className="text-xs text-warn">کلید اتصال جدید برای «{newTokenAgentName}» صادر شده است. این کلید فقط همین یک‌بار نمایش داده می‌شود؛ آن را در محل امن نگه دارید.</p><code className="block break-all text-xs" dir="ltr">{newToken}</code><Btn tone="ghost" onClick={()=>void navigator.clipboard.writeText(newToken)}>کپی کلید اتصال</Btn></div>:null}
      {agents.length?<div className="space-y-2">{agents.map(a=>{
        const health=healthChecks[a.id];
        return <div key={a.id} className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-line bg-surface p-3">
          <div className="min-w-0"><p className="text-sm font-medium">{a.name}</p><p className="text-xs text-muted">{a.enabled?"فعال":"غیرفعال"} · آخرین ارتباط سرور: {a.last_seen_at??"هنوز متصل نشده"}</p>
            {health?<p className={`mt-1 text-xs ${health.state==="connected"?"text-emerald-600":health.state==="offline"?"text-danger":"text-muted"}`}>{health.state==="checking"?"در حال تست اتصال…":health.state==="connected"?`Agent متصل · نسخه ${health.version} · ${health.latencyMs} ms`:`Agent در دسترس نیست · ${health.message}`}</p>:null}
          </div><div className="flex flex-wrap gap-2"><Btn tone="ghost" onClick={()=>void testAgentConnection(a.id)} disabled={!a.enabled||health?.state==="checking"||busy}>{health?.state==="checking"?"در حال تست…":"تست اتصال Agent"}</Btn>{a.enabled?<><Btn tone="ghost" onClick={()=>void rotateAgentToken(a.id,a.name)} disabled={busy}>صدور مجدد کلید</Btn><Btn tone="ghost" onClick={()=>void disableAgent(a.id)} disabled={busy}>غیرفعال‌سازی</Btn></>:null}</div>
        </div>;
      })}</div>:<p className="text-xs text-muted">هنوز کامپیوتر صندوقی ثبت نشده است.</p>}
    </div>
    <div className="space-y-3">
      <p className="text-sm font-semibold">۲. {editingTerminalId?"ویرایش کارتخوان":"افزودن کارتخوان شبکه‌ای"}</p>
      <div className="grid gap-3 sm:grid-cols-2">
        <Field label="کامپیوتر صندوق"><select className={inputCls} value={agentId} onChange={e=>setAgentId(e.target.value)}><option value="">انتخاب کنید</option>{agents.filter(a=>Boolean(a.enabled)).map(a=><option key={a.id} value={a.id}>{a.name}</option>)}</select></Field>
        <Field label="نام کارتخوان"><input className={inputCls} value={terminalName} onChange={e=>setTerminalName(e.target.value)}/></Field>
        <Field label="شرکت پرداخت"><select className={inputCls} value={provider} onChange={e=>{const value=e.target.value;setProvider(value);if(value==="sep"){setDriverCode("sep_ssp1126");setPort("1197");setConnectionMode("lan_ssp1126");}}}><option value="unknown">نامشخص</option><option value="behpardakht">به‌پرداخت ملت</option><option value="sep">پرداخت الکترونیک سامان‌کیش (سپ)</option><option value="iran_kish">ایران‌کیش</option><option value="asan_pardakht">آسان پرداخت</option><option value="pasargad">پاسارگاد</option><option value="parsian">پارسیان</option><option value="other">سایر</option></select></Field>
        <Field label="مدل دستگاه"><input className={inputCls} value={model} onChange={e=>setModel(e.target.value)} placeholder="مدل کارتخوان"/></Field>
        <Field label="کد درایور"><input className={inputCls} value={driverCode} onChange={e=>setDriverCode(e.target.value)} placeholder="unconfigured"/></Field>
        {provider==="sep"&&<p className="sm:col-span-2 rounded-lg border border-line bg-bg p-3 text-xs leading-6 text-muted">سامان‌کیش (سپ): کد مسیر LAN برابر sep_ssp1126 است، اما اجرای خرید در این نسخه تا تأیید امضای واقعی SDK غیرفعال است. راهنمای PDF پورت تعیین نمی‌کند؛ 1197 فقط مقدار پیش‌فرض گزارش‌شده در منبع غیررسمی است.</p>}
        <Field label="روش ارتباط با کارتخوان"><select className={inputCls} value={connectionMode} onChange={e=>setConnectionMode(e.target.value as "lan_ssp1126"|"central_pcpos")}><option value="lan_ssp1126">اتصال مستقیم شبکه (SSP1126)</option><option value="central_pcpos">سرویس مرکزی سپ (Central PC-POS)</option></select></Field>
        {connectionMode==="lan_ssp1126"?<><Field label="نوع شبکه"><select className={inputCls} value={connection} onChange={e=>setConnection(e.target.value as "lan"|"wifi")}><option value="lan">کابل شبکه (LAN)</option><option value="wifi">Wi-Fi</option></select></Field><Field label="IP کارتخوان"><input className={inputCls} value={host} onChange={e=>setHost(e.target.value)} placeholder="192.168.1.100"/></Field><Field label="پورت"><input className={inputCls} type="number" min="1" max="65535" value={port} onChange={e=>setPort(e.target.value)}/></Field></>:<p className="sm:col-span-2 rounded-lg border border-line bg-bg p-3 text-xs leading-6 text-muted">این مسیر از سرویس Central PC-POS سپ استفاده می‌کند و به IP/پورت کارتخوان نیاز ندارد. اطلاعات پذیرنده و کلیدهای دسترسی هنوز در سامانه ذخیره نمی‌شوند؛ تا دریافت مستندات رسمی و پیاده‌سازی امن اعتبارنامه‌ها، پرداخت واقعی غیرفعال می‌ماند.</p>}
        <Field label="کلید محلی دستگاه"><input className={inputCls} value={localKey} onChange={e=>setLocalKey(e.target.value)} placeholder="terminal-1"/></Field>
      </div>
      <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={isDefault} onChange={e=>setIsDefault(e.target.checked)}/> انتخاب به‌عنوان کارتخوان پیش‌فرض</label>
      <div className="rounded-lg bg-bg p-3 text-xs leading-6 text-muted">برای سامان‌کیش، مسیر sep_ssp1126 تا تکمیل بررسی SDK پرداخت انجام نمی‌دهد. راهنمای رسمی، ثبت SSP1126.PcPos.dll با RegAsm و استفاده از تستر SamanPardakht_SSP1126.exe را لازم می‌داند. برای سایر شرکت‌ها فقط از درایور تأییدشده همان شرکت استفاده کنید.</div>
      <div className="flex flex-wrap gap-2"><Btn onClick={()=>void saveTerminal()} disabled={busy||!agentId||!terminalName.trim()||!localKey.trim()||(connectionMode==="lan_ssp1126"&&(!host.trim()||!Number.isInteger(Number(port))||Number(port)<1||Number(port)>65535))}>{editingTerminalId?"ذخیره تغییرات کارتخوان":"ذخیره کارتخوان"}</Btn>{editingTerminalId?<Btn tone="ghost" onClick={cancelEdit} disabled={busy}>لغو ویرایش</Btn>:null}</div>
      {terminals.length?<div className="space-y-2">{terminals.map(t=>{
        const check=terminalChecks[t.id];
        return <div key={t.id} className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-line bg-surface p-3"><div className="min-w-0"><p className="text-sm font-medium">{t.name}</p><p className="text-xs text-muted" dir="ltr">{t.connection_mode==="central_pcpos"?"Central PC-POS":`${t.host??"—"}:${t.port??"—"}`} · {t.provider_code??"unknown"} · {t.driver_code??"unconfigured"}</p><p className="text-xs text-muted">{t.enabled?"فعال":"غیرفعال"}{t.is_default?" · پیش‌فرض":""} · {t.agent_name??""}</p>
          {check?<p className={`mt-1 text-xs ${check.state==="connected"?"text-emerald-600":check.state==="offline"?"text-danger":"text-muted"}`}>{check.state==="checking"?"در حال تست شبکه…":check.state==="connected"?`TCP متصل · ${check.latencyMs} ms · ${check.message}`:`TCP ناموفق · ${check.message}`}</p>:null}
        </div><div className="flex flex-wrap gap-2">{t.agent_enabled&&t.enabled&&t.connection_mode!=="central_pcpos"?<Btn tone="ghost" onClick={()=>void testTerminalNetwork(t)} disabled={check?.state==="checking"||busy}>{check?.state==="checking"?"در حال تست…":"تست شبکه کارتخوان"}</Btn>:null}{t.agent_enabled?<Btn tone="ghost" onClick={()=>startEdit(t)} disabled={busy}>ویرایش</Btn>:null}{t.enabled?<Btn tone="ghost" onClick={()=>void disableTerminal(t.id)} disabled={busy}>غیرفعال‌سازی</Btn>:null}</div></div>;
      })}</div>:null}
    </div>
    {note?<p className="text-sm text-muted" role="status">{note}</p>:null}
  </Card><TerminalConnectionGuide /></>;
}
