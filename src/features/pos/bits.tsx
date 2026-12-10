import type { ReactNode } from "react";

export function Field({
  label,
  children,
}: {
  label: string;
  children: ReactNode;
}) {
  return (
    <label className="pos-field block min-w-0 space-y-1.5 text-sm">
      <span className="pos-field-label block font-semibold text-muted">{label}</span>
      {children}
    </label>
  );
}

export const inputCls =
  "pos-input w-full min-h-11 rounded-xl border border-line bg-surface px-3 py-2.5 text-ink outline-none transition-colors duration-150 placeholder:text-muted/70 hover:border-leaf/50 focus:border-chili focus:ring-4 focus:ring-chili/10 disabled:cursor-not-allowed disabled:opacity-60";

export function Btn({
  children,
  onClick,
  tone = "chili",
  type = "button",
  disabled,
  className = "",
}: {
  children: ReactNode;
  onClick?: () => void;
  tone?: "chili" | "leaf" | "ghost" | "ink";
  type?: "button" | "submit";
  disabled?: boolean;
  className?: string;
}) {
  const map = {
    chili: "bg-chili text-chili-ink",
    leaf: "bg-leaf text-leaf-ink",
    ghost: "bg-surface text-ink border border-line",
    ink: "bg-chili text-chili-ink",
  } as const;
  return (
    <button
      type={type}
      disabled={disabled}
      onClick={onClick}
      className={`pos-btn inline-flex min-h-11 items-center justify-center gap-2 rounded-xl px-4 py-2.5 text-sm font-bold transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-chili/30 disabled:cursor-not-allowed disabled:opacity-50 ${map[tone]} ${className}`}
    >
      {children}
    </button>
  );
}

export function Card({ children, className = "" }: { children: ReactNode; className?: string }) {
  return (
    <section className={`pos-card min-w-0 box-border rounded-[var(--radius-card)] border border-line bg-surface p-5 shadow-[var(--shadow-card)] ${className}`}>
      {children}
    </section>
  );
}

export function PageHeading({ title, description, icon }: { title: string; description?: string; icon?: ReactNode }) {
  return (
    <header className="pos-page-heading min-w-0 flex-1 text-right" dir="rtl">
      <span className="pos-page-heading-mark" aria-hidden="true">
        {icon ?? <span />}
      </span>
      <div className="min-w-0 flex-1">
        <h2 className="break-words">{title}</h2>
        {description ? <p className="break-words">{description}</p> : null}
      </div>
    </header>
  );
}

export function SectionHeading({ title, description, className = "" }: { title: string; description?: string; className?: string }) {
  return (
    <div className={`mb-3 flex min-w-0 flex-col gap-0.5 border-b border-line pb-2 ${className}`}>
      <h3 className="text-sm font-bold text-ink">{title}</h3>
      {description ? <p className="text-xs leading-5 text-muted">{description}</p> : null}
    </div>
  );
}

export function Empty({ text }: { text: string }) {
  return <p className="py-8 text-center text-muted">{text}</p>;
}
