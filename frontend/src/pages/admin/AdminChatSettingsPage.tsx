import { useState } from "react";
import { PageHeader, Panel, buttonPrimary } from "@/components/inventory/InventoryUi";

export default function AdminChatSettingsPage() {
  const [online, setOnline] = useState(true);
  const [saved, setSaved] = useState(false);

  return (
    <div className="space-y-6">
      <PageHeader title="Chat Desk Settings" subtitle="Control public chat widget availability and offline response banner." />
      <Panel className="space-y-4">
        {saved && (
          <p className="rounded-2xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm font-medium text-emerald-700 dark:text-emerald-300">
            Chat settings saved.
          </p>
        )}
        <label className="flex items-center justify-between gap-4 rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/55 p-4 cursor-pointer">
          <div>
            <p className="font-display text-sm font-bold text-[var(--color-text)]">Desk Online Status</p>
            <p className="mt-0.5 text-xs text-[var(--color-text-secondary)]">Allow visitors to open live support threads.</p>
          </div>
          <input
            type="checkbox"
            checked={online}
            onChange={(e) => setOnline(e.target.checked)}
            className="h-5 w-5 accent-[var(--color-accent)]"
          />
        </label>
        <button
          type="button"
          onClick={() => {
            setSaved(true);
            setTimeout(() => setSaved(false), 2500);
          }}
          className={buttonPrimary}
        >
          Save Chat Settings
        </button>
      </Panel>
    </div>
  );
}
