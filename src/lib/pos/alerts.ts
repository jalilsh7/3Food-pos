export type PosAlertEvent = "order_created" | "online_order" | "payment_success" | "operation_error" | "order_cancelled" | "low_stock" | "out_of_stock" | "server_error";
export type PosAlertPreferences = {
  enabled: boolean;
  volume: number;
  browserNotifications: boolean;
  inAppNotifications: boolean;
  repeatNewOrders: boolean;
  repeatIntervalSeconds: number;
  events: Record<PosAlertEvent, boolean>;
};
export const POS_ALERT_DEFAULTS: PosAlertPreferences = {
  enabled: true, volume: 65, browserNotifications: false, inAppNotifications: true,
  repeatNewOrders: false, repeatIntervalSeconds: 60,
  events: { order_created: true, online_order: true, payment_success: true, operation_error: true, order_cancelled: true, low_stock: true, out_of_stock: true, server_error: true },
};
const STORAGE_PREFIX = "3food-pos-alerts-v1:";
export function readPosAlertPreferences(userId: number | string): PosAlertPreferences {
  try {
    const raw = localStorage.getItem(STORAGE_PREFIX + String(userId));
    if (!raw) return POS_ALERT_DEFAULTS;
    const value = JSON.parse(raw) as Partial<PosAlertPreferences>;
    return { ...POS_ALERT_DEFAULTS, ...value, events: { ...POS_ALERT_DEFAULTS.events, ...(value.events ?? {}) } };
  } catch { return POS_ALERT_DEFAULTS; }
}
export function savePosAlertPreferences(userId: number | string, value: PosAlertPreferences) {
  try { localStorage.setItem(STORAGE_PREFIX + String(userId), JSON.stringify(value)); } catch { /* private browsing/storage quota: keep in-memory settings */ }
}
const PATTERNS: Record<PosAlertEvent, number[]> = {
  order_created: [880, 120], online_order: [980, 100, 980, 100], payment_success: [660, 90, 880, 120],
  operation_error: [260, 180, 220, 180], order_cancelled: [420, 120, 300, 120],
  low_stock: [520, 160, 420, 160], out_of_stock: [360, 140, 300, 140, 240, 180], server_error: [300, 200, 300, 200],
};
let audioContext: AudioContext | null = null;
export async function playPosAlert(event: PosAlertEvent, prefs: PosAlertPreferences) {
  if (!prefs.enabled || prefs.events[event] === false) return;
  try {
    const Ctx = window.AudioContext || (window as typeof window & { webkitAudioContext?: typeof AudioContext }).webkitAudioContext;
    if (!Ctx) return;
    audioContext ??= new Ctx();
    if (audioContext.state === "suspended") await audioContext.resume();
    const [frequency, duration, ...rest] = PATTERNS[event];
    const sequence = [frequency, ...rest.filter((_, i) => i % 2 === 0)];
    let offset = audioContext.currentTime;
    sequence.forEach((hz, index) => {
      const osc = audioContext!.createOscillator();
      const gain = audioContext!.createGain();
      osc.type = "sine"; osc.frequency.value = hz;
      gain.gain.setValueAtTime(0.0001, offset);
      gain.gain.exponentialRampToValueAtTime(Math.max(0.005, Math.min(0.18, prefs.volume / 550)), offset + 0.015);
      gain.gain.exponentialRampToValueAtTime(0.0001, offset + duration / 1000);
      osc.connect(gain); gain.connect(audioContext!.destination);
      osc.start(offset); osc.stop(offset + duration / 1000 + 0.02);
      offset += duration / 1000 + 0.07;
    });
  } catch { /* browser audio may be unavailable until the user interacts */ }
}
export function showPosNotification(event: PosAlertEvent, title: string, body: string, prefs: PosAlertPreferences) {
  if (!prefs.inAppNotifications && !prefs.browserNotifications) return;
  window.dispatchEvent(new CustomEvent("3food:toast", { detail: { title, body, event } }));
  if (prefs.browserNotifications && "Notification" in window && Notification.permission === "granted" && document.visibilityState === "hidden") {
    try { new Notification(title, { body, tag: "3food-" + event }); } catch { /* unsupported browser notification */ }
  }
}
export function emitPosAlert(event: PosAlertEvent, title: string, body: string) {
  window.dispatchEvent(new CustomEvent("3food:alert", { detail: { event, title, body } }));
}
