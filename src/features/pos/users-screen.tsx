import { useEffect, useState, type FormEvent } from "react";
import { Btn, Card, Field, PageHeading, inputCls, SectionHeading } from "./bits";
import { phpApi, type ManagedUser } from "@/lib/api/php-client";
import type { Role } from "@/lib/pos/model";

// eslint-disable-next-line react-refresh/only-export-components
export const ROLE_LABEL: Record<Role, string> = {
  manager: "مدیر",
  cashier: "صندوقدار",
  kitchen: "آشپز",
};

export function UsersScreen() {
  const [users, setUsers] = useState<ManagedUser[]>([]);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [draft, setDraft] = useState({ username: "", display_name: "", password: "", role: "cashier" as Role });
  const [rolePermissions, setRolePermissions] = useState<Record<Role, string[]>>({ manager: [], cashier: [], kitchen: [] });
  const [permissionsBusy, setPermissionsBusy] = useState(false);
  const permissionOptions = [
    ["dashboard","داشبورد مدیریت"],["pos","فروش"],["orders","سفارش‌ها"],["menu","مدیریت منو"],
    ["stock","انبار"],["customers","باشگاه و تخفیف"],["reports","گزارش‌ها"],
    ["site-reports","گزارش‌های سایت"],["expenses","هزینه‌ها"],["sms","پیامک و کمپین‌ها"],
    ["users","مدیریت کاربران"],["settings","تنظیمات"],
  ] as const;
  const rolePermissionCeilings: Record<Role, string[]> = {
    manager: permissionOptions.map(([key]) => key),
    cashier: ["pos", "orders", "customers"],
    kitchen: ["orders"],
  };

  async function refresh() {
    setLoading(true);
    try {
      const [result, access] = await Promise.all([phpApi.listUsers(), phpApi.getRolePermissions()]);
      setUsers(result.users);
      setRolePermissions(access.permissions);
      setError("");
    } catch (err) {
      setError(err instanceof Error ? err.message : "دریافت کاربران انجام نشد");
    } finally {
      setLoading(false);
    }
  }

  useEffect(() => { queueMicrotask(() => { void refresh(); }); }, []);

  async function create(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setBusy(true);
    setError("");
    try {
      await phpApi.createUser(draft);
      setDraft({ username: "", display_name: "", password: "", role: "cashier" });
      await refresh();
    } catch (err) {
      setError(err instanceof Error ? err.message : "ساخت حساب انجام نشد");
    } finally {
      setBusy(false);
    }
  }

  async function changeUser(user: ManagedUser, patch: Partial<Pick<ManagedUser, "role" | "is_active">>) {
    setBusy(true);
    setError("");
    try {
      await phpApi.updateUser(user.id, patch);
      await refresh();
    } catch (err) {
      setError(err instanceof Error ? err.message : "تغییر حساب انجام نشد");
    } finally {
      setBusy(false);
    }
  }

  async function savePermissions(role: Role) {
    setPermissionsBusy(true);
    setError("");
    try {
      const result = await phpApi.saveRolePermissions(role, rolePermissions[role]);
      setRolePermissions((current) => ({ ...current, [role]: result.permissions }));
    } catch (err) {
      setError(err instanceof Error ? err.message : "ذخیره دسترسی‌ها انجام نشد");
    } finally {
      setPermissionsBusy(false);
    }
  }

  return (
    <div className="pos-users-screen space-y-4">
      <PageHeading title="مدیریت کاربران" description="حساب‌ها، نقش‌ها و سطح دسترسی اعضای تیم را مدیریت کنید." />
      <Card>
        <h3 className="mb-3 font-semibold">ساخت حساب جدید</h3>
        <form className="grid gap-2 sm:grid-cols-2" onSubmit={(event) => void create(event)}>
          <Field label="نام کاربری"><input className={inputCls} minLength={4} maxLength={64} pattern="[A-Za-z0-9._-]+" value={draft.username} onChange={(e) => setDraft({ ...draft, username: e.target.value })} required /></Field>
          <Field label="نام نمایشی"><input className={inputCls} maxLength={120} value={draft.display_name} onChange={(e) => setDraft({ ...draft, display_name: e.target.value })} required /></Field>
          <Field label="رمز اولیه (حداقل ۱۲ نویسه)"><input className={inputCls} type="password" minLength={12} maxLength={200} autoComplete="new-password" value={draft.password} onChange={(e) => setDraft({ ...draft, password: e.target.value })} required /></Field>
          <Field label="نقش"><select className={inputCls} value={draft.role} onChange={(e) => setDraft({ ...draft, role: e.target.value as Role })}><option value="cashier">صندوقدار</option><option value="kitchen">آشپز</option><option value="manager">مدیر</option></select></Field>
          <div className="sm:col-span-2"><Btn type="submit" disabled={busy}>{busy ? "در حال ذخیره..." : "ساخت حساب"}</Btn></div>
        </form>
      </Card>
      <Card>
        <SectionHeading title="سطح دسترسی نقش‌ها" description="این تنظیمات برای همه حساب‌های دارای همان نقش اعمال می‌شود؛ فقط بخش‌های مجاز در سقف نقش قابل انتخاب‌اند و درخواست مستقیم به بخش‌های غیرمجاز هم در سرور مسدود می‌شود." />
        <div className="mt-4 space-y-5">
          {(["manager","cashier","kitchen"] as Role[]).map((role) => (
            <section key={role} className="rounded-xl border border-line p-3">
              <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <h4 className="font-semibold">{ROLE_LABEL[role]}</h4>
                <Btn disabled={loading || permissionsBusy} onClick={() => void savePermissions(role)}>{permissionsBusy ? "در حال ذخیره..." : "ذخیره دسترسی‌ها"}</Btn>
              </div>
              <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                {permissionOptions.filter(([key]) => role === "manager" || (role === "cashier" && ["pos", "orders", "customers"].includes(key)) || (role === "kitchen" && key === "orders")).map(([key,label]) => (
                  <label key={key} className="flex items-center gap-2 rounded-lg bg-bg px-3 py-2 text-sm">
                    <input type="checkbox" checked={rolePermissions[role].includes(key)} disabled={loading || permissionsBusy || !rolePermissionCeilings[role].includes(key) || (role === "manager" && key === "users")} onChange={(event) => setRolePermissions((current) => ({...current,[role]:event.target.checked ? [...current[role],key] : current[role].filter((item) => item !== key)}))} />
                    <span className={!rolePermissionCeilings[role].includes(key) ? "text-muted" : undefined}>{label}{role === "manager" && key === "users" ? " (ضروری)" : !rolePermissionCeilings[role].includes(key) ? " (غیرفعال برای این نقش)" : ""}</span>
                  </label>
                ))}
              </div>
            </section>
          ))}
        </div>
      </Card>
      {error ? <p className="text-sm text-warn">{error}</p> : null}
      {loading ? <p className="text-sm text-muted">در حال دریافت کاربران...</p> : users.map((user) => (
        <Card key={user.id}>
          <div className="flex flex-wrap items-center justify-between gap-3">
            <div>
              <p className="font-semibold">{user.display_name} — {user.username}</p>
              <p className="text-xs text-muted">{ROLE_LABEL[user.role]} · {user.is_active ? "فعال" : "غیرفعال"}{user.must_change_password ? " · نیازمند تغییر رمز" : ""}</p>
            </div>
            <div className="flex flex-wrap items-center gap-2">
              <select className={inputCls} aria-label="نقش کاربر" value={user.role} disabled={busy} onChange={(e) => void changeUser(user, { role: e.target.value as Role })}>
                <option value="cashier">صندوقدار</option><option value="kitchen">آشپز</option><option value="manager">مدیر</option>
              </select>
              <Btn tone="ghost" disabled={busy} onClick={() => void changeUser(user, { is_active: !user.is_active })}>{user.is_active ? "غیرفعال‌کردن" : "فعال‌کردن"}</Btn>
            </div>
          </div>
        </Card>
      ))}
    </div>
  );
}
