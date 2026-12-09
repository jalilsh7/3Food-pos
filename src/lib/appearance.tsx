import { createContext, useContext, useEffect, useRef, useState, type ReactNode } from "react";
import { phpApi, type AppearanceSettings } from "@/lib/api/php-client";
// eslint-disable-next-line react-refresh/only-export-components
export const DEFAULT_APPEARANCE: AppearanceSettings = { brandName:"صندوق فروشگاهی",primary:"#174b3f",secondary:"#9bdc6b",mode:"light",fontFamily:"custom",fontUrl:null,fontName:null,fontSize:15,cardRadius:16,buttonRadius:12,logoUrl:null };

// eslint-disable-next-line react-refresh/only-export-components
export const APPEARANCE_PRESETS = [
 { id:"royal", name:"سبز سلطنتی", description:"اصیل، مطمئن و مناسب فضای رستورانی", primary:"#14532d", secondary:"#0f766e" },
 { id:"ocean", name:"آبی اقیانوسی", description:"آرام، حرفه‌ای و شفاف", primary:"#1d4ed8", secondary:"#0891b2" },
 { id:"violet", name:"بنفش مدرن", description:"خاص، خلاق و امروزی", primary:"#6d28d9", secondary:"#c026d3" },
 { id:"teal", name:"فیروزه‌ای گرم", description:"تازه و پرانرژی با تأکید کهربایی", primary:"#0f766e", secondary:"#d97706" },
 { id:"graphite", name:"زغالی لوکس", description:"مینیمال و شیک با جزئیات طلایی", primary:"#334155", secondary:"#b45309" },
 { id:"orange-white", name:"نارنجی و سفید", description:"مدرن، پرانرژی و روشن؛ مناسب محیط فروش", primary:"#ea580c", secondary:"#f59e0b", mode:"light" },
 { id:"ice-blue", name:"آبی یخی", description:"سفید تمیز با آبی شفاف و حس تکنولوژیک", primary:"#2563eb", secondary:"#06b6d4", mode:"light" },
 { id:"coral", name:"مرجانی و صورتی", description:"گرم، دوستانه و امروزی با زمینه روشن", primary:"#e11d48", secondary:"#f97316", mode:"light" },
] as const;
type AppearanceContextValue={settings:AppearanceSettings;update:(patch:Partial<AppearanceSettings>)=>void;save:()=>Promise<void>;reset:()=>Promise<void>;uploadLogo:(file:File)=>Promise<void>;uploadFont:(file:File)=>Promise<void>;loading:boolean};
const AppearanceContext=createContext<AppearanceContextValue|null>(null);
function safeColor(value:unknown,fallback:string){return typeof value==="string"&&/^#[0-9a-f]{6}$/i.test(value)?value:fallback;}
function boundedNumber(value:unknown,fallback:number,min:number,max:number){const number=Number(value);return Number.isFinite(number)?Math.min(max,Math.max(min,Math.round(number))):fallback;}
function normalizeAppearanceSettings(value:Partial<AppearanceSettings>|null|undefined):AppearanceSettings{
 const merged={...DEFAULT_APPEARANCE,...(value??{})};
 const fontUrl=typeof merged.fontUrl==="string"&&/^\/uploads\/fonts\/[a-f0-9]{32}\.(woff|woff2|ttf|otf)$/i.test(merged.fontUrl)?merged.fontUrl:null;
 const logoUrl=typeof merged.logoUrl==="string"&&/^\/uploads\/appearance\/[a-f0-9]{32}\.(png|jpg|webp)$/i.test(merged.logoUrl)?merged.logoUrl:null;
 return {
  brandName:typeof merged.brandName==="string"&&merged.brandName.trim()?merged.brandName.trim().slice(0,80):DEFAULT_APPEARANCE.brandName,
  primary:safeColor(merged.primary,DEFAULT_APPEARANCE.primary),
  secondary:safeColor(merged.secondary,DEFAULT_APPEARANCE.secondary),
  mode:merged.mode==="dark"?"dark":"light",
  // "byekan" is a legacy value; the current contract uses "custom" with
  // the bundled B Yekan font as its fallback when no uploaded font exists.
  fontFamily:"custom",
  fontUrl,
  fontName:fontUrl&&typeof merged.fontName==="string"&&merged.fontName.trim()?merged.fontName.trim().slice(0,120):null,
  fontSize:boundedNumber(merged.fontSize,DEFAULT_APPEARANCE.fontSize,13,20),
  cardRadius:boundedNumber(merged.cardRadius,DEFAULT_APPEARANCE.cardRadius,8,28),
  buttonRadius:boundedNumber(merged.buttonRadius,DEFAULT_APPEARANCE.buttonRadius,6,24),
  logoUrl
 };
}
function applyAppearance(s:AppearanceSettings){
 const root=document.documentElement,dark=s.mode==="dark";
 const brand=(s.brandName||"صندوق فروشگاهی").trim()||"صندوق فروشگاهی";
 document.title="3Food POS";
 const icon=document.querySelector<HTMLLinkElement>('link[rel="icon"]');
 if(icon&&s.logoUrl){icon.removeAttribute("type");icon.href=s.logoUrl;}
 else if(icon){icon.type="image/svg+xml";icon.href="/favicon.svg";}
 const secondary=safeColor(s.secondary,DEFAULT_APPEARANCE.secondary);
 const resolvedSecondary=dark&&secondary.toLowerCase()===DEFAULT_APPEARANCE.secondary?"#5eead4":secondary;
 root.style.colorScheme=dark?"dark":"light";
 const fonts=s.fontUrl?'"PosCustomFont", "B Yekan", "BYekan", Tahoma, sans-serif':'"B Yekan", "BYekan", Tahoma, sans-serif';
 if(s.fontUrl){let style=document.getElementById("pos-custom-font-face") as HTMLStyleElement|null;if(!style){style=document.createElement("style");style.id="pos-custom-font-face";document.head.appendChild(style);}style.textContent=`@font-face{font-family:"PosCustomFont";src:url("${s.fontUrl}") format("${s.fontUrl.endsWith(".woff2")?"woff2":s.fontUrl.endsWith(".woff")?"woff":s.fontUrl.endsWith(".otf")?"opentype":"truetype"}");font-style:normal;font-weight:100 1000;font-display:swap;}`;}else{document.getElementById("pos-custom-font-face")?.remove();}
 root.style.setProperty("--color-chili",safeColor(s.primary,DEFAULT_APPEARANCE.primary));root.style.setProperty("--color-leaf",resolvedSecondary);
 root.style.setProperty("--color-bg",dark?"#111a16":"#f7f9f8");root.style.setProperty("--color-surface",dark?"#1b2821":"#ffffff");root.style.setProperty("--color-ink",dark?"#f0f6f1":"#182522");
 root.style.setProperty("--color-muted",dark?"#b2c2b7":"#71807b");root.style.setProperty("--color-line",dark?"#52685a":"#e7edeb");root.style.setProperty("--color-price",dark?"#86efac":safeColor(s.primary,DEFAULT_APPEARANCE.primary));
 root.style.setProperty("--color-leaf-ink",dark?"#14362e":"#f0fdfa");root.style.setProperty("--color-warn",dark?"#fdba74":"#9a3412");root.style.setProperty("--color-warn-bg",dark?"#3b2a1f":"#fff1e6");
 root.style.setProperty("--color-overlay",dark?"rgb(0 0 0 / 0.64)":"rgb(23 37 29 / 0.42)");root.style.setProperty("--shadow-card",dark?"0 14px 36px rgb(0 0 0 / 0.22)":"0 2px 12px rgb(22 48 41 / 0.045), 0 1px 2px rgb(22 48 41 / 0.035)");
 root.style.setProperty("--radius-card",`${Math.min(28,Math.max(8,s.cardRadius))}px`);root.style.setProperty("--radius-2xl",`${Math.min(28,Math.max(8,s.cardRadius))}px`);
 root.style.setProperty("--radius-xl",`${Math.min(24,Math.max(6,s.buttonRadius))}px`);root.style.setProperty("--font-sans",fonts);
 root.style.setProperty("--app-font-size",`${Math.min(20,Math.max(13,s.fontSize))}px`);root.dataset.theme=dark?"dark":"light";
}
export function AppearanceProvider({children}:{children:ReactNode}){
 const [settings,setSettings]=useState(DEFAULT_APPEARANCE),[loading,setLoading]=useState(true),dirty=useRef(false),revision=useRef(0);
 useEffect(()=>{applyAppearance(settings);},[settings]);
 useEffect(()=>{let active=true,inFlight=false;const refresh=async()=>{if(!active||inFlight||dirty.current||document.visibilityState==="hidden")return;inFlight=true;try{const r=await phpApi.getAppearance();if(active&&!dirty.current){const loaded=normalizeAppearanceSettings(r.settings);if(loaded.primary.toLowerCase()==="#c2410c")loaded.primary=DEFAULT_APPEARANCE.primary;if(loaded.secondary.toLowerCase()==="#1f6b4a")loaded.secondary=DEFAULT_APPEARANCE.secondary;setSettings(loaded);}}catch{/* Keep last known theme. */}finally{inFlight=false;if(active)setLoading(false);}};
 void refresh();const timer=window.setInterval(()=>void refresh(),15000);const visible=()=>{if(document.visibilityState==="visible")void refresh();};
 window.addEventListener("focus",visible);document.addEventListener("visibilitychange",visible);
 return()=>{active=false;window.clearInterval(timer);window.removeEventListener("focus",visible);document.removeEventListener("visibilitychange",visible);};},[]);
 const update=(patch:Partial<AppearanceSettings>)=>{revision.current+=1;dirty.current=true;setSettings(s=>normalizeAppearanceSettings({...s,...patch}));};
 const save=async()=>{const savedRevision=revision.current;const payload=normalizeAppearanceSettings(settings);const r=await phpApi.saveAppearance(payload);if(revision.current===savedRevision){dirty.current=false;setSettings(normalizeAppearanceSettings(r.settings));}else{dirty.current=true;}};
 const reset=async()=>{const resetRevision=revision.current;const r=await phpApi.resetAppearance();if(revision.current!==resetRevision){dirty.current=true;return;}dirty.current=false;const next=normalizeAppearanceSettings(r.settings);if(next.primary.toLowerCase()==="#c2410c")next.primary=DEFAULT_APPEARANCE.primary;if(next.secondary.toLowerCase()==="#1f6b4a")next.secondary=DEFAULT_APPEARANCE.secondary;setSettings(next);};
 const uploadLogo=async(file:File)=>{if(!["image/png","image/jpeg","image/webp"].includes(file.type))throw Error("لوگو باید PNG، JPG یا WebP باشد.");if(file.size<1||file.size>512*1024)throw Error("حجم لوگو باید حداکثر ۵۱۲ کیلوبایت باشد.");
 const data=await new Promise<string>((resolve,reject)=>{const reader=new FileReader();reader.onerror=()=>reject(Error("خواندن فایل لوگو انجام نشد."));reader.onload=()=>typeof reader.result==="string"?resolve(reader.result):reject(Error("فایل لوگو معتبر نیست."));reader.readAsDataURL(file);});
 const r=await phpApi.uploadAppearanceLogo(data.slice(data.indexOf(",")+1));update({logoUrl:r.logo_url});};
 const uploadFont=async(file:File)=>{const allowed=["font/woff","font/woff2","font/ttf","font/otf","application/font-woff","application/octet-stream"];const ext=file.name.toLowerCase().split(".").pop();if(!["woff","woff2","ttf","otf"].includes(ext||"")||(!allowed.includes(file.type)&&file.type!==""))throw Error("فقط فایل فونت WOFF، WOFF2، TTF یا OTF پذیرفته می‌شود.");if(file.size<1||file.size>5*1024*1024)throw Error("حجم فایل فونت باید حداکثر ۵ مگابایت باشد.");const data=await new Promise<string>((resolve,reject)=>{const reader=new FileReader();reader.onerror=()=>reject(Error("خواندن فایل فونت انجام نشد."));reader.onload=()=>typeof reader.result==="string"?resolve(reader.result):reject(Error("فایل فونت معتبر نیست."));reader.readAsDataURL(file);});const r=await phpApi.uploadAppearanceFont(data.slice(data.indexOf(",")+1),file.name);update({fontFamily:"custom",fontUrl:r.font_url,fontName:r.font_name});};
 const value={settings,update,save,reset,uploadLogo,uploadFont,loading};
 return <AppearanceContext.Provider value={value}>{children}</AppearanceContext.Provider>;
}
export function useAppearance(){const value=useContext(AppearanceContext);if(!value)throw Error("useAppearance must be used inside AppearanceProvider");return value;}
