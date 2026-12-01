import { useMemo, useState } from "react";
import { BarChart3 } from "lucide-react";
import { useAuth } from "@/app/providers/useAuth";
import { canExportReports, visibleReportTabs, type ReportKey, type ReportPreset } from "@/lib/reports";
import OverviewPanel from "@/components/admin/reports/OverviewPanel";
import ExceptionsPanel from "@/components/admin/reports/ExceptionsPanel";
import DataReportPanel from "@/components/admin/reports/DataReportPanel";
import { REPORT_CONFIGS } from "@/components/admin/reports/reportConfigs";

const todayInAccra = () => new Intl.DateTimeFormat("en-CA", { timeZone: "Africa/Accra" }).format(new Date());

type DataReportKey = Exclude<ReportKey, "overview" | "exceptions">;

/**
 * Phase 19 — management reports.
 *
 * One tab per reporting permission. The period is shared across tabs so a user
 * comparing catering with production keeps the same window while switching.
 */
export default function AdminReportsPage() {
  const { user } = useAuth();
  const tabs = useMemo(
    () => visibleReportTabs(user?.permissions ?? [], user?.roles ?? []),
    [user],
  );
  const canExport = canExportReports(user?.permissions ?? [], user?.roles ?? []);

  const [selectedKey, setSelectedKey] = useState<ReportKey | null>(null);
  const [preset, setPreset] = useState<ReportPreset>("this_month");
  const [from, setFrom] = useState(todayInAccra);
  const [to, setTo] = useState(todayInAccra);

  const activeKey = selectedKey && tabs.some((tab) => tab.key === selectedKey) ? selectedKey : tabs[0]?.key;

  const controls = { preset, from, to, onPreset: setPreset, onFrom: setFrom, onTo: setTo };

  if (tabs.length === 0) {
    return (
      <section className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-6">
        <h1 className="text-lg font-black text-[var(--color-text)]">Management reports</h1>
        <p className="mt-2 text-sm text-[var(--color-text-secondary)]">
          Your role does not include a reporting permission. Ask an administrator to grant the reporting area you need in Roles &amp; Permissions.
        </p>
      </section>
    );
  }

  return (
    <div className="space-y-4">
      <header className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <h1 className="flex items-center gap-2 text-xl font-black tracking-tight text-[var(--color-text)]">
            <BarChart3 size={20} className="text-[var(--color-accent)]" />
            Management reports
          </h1>
          <p className="mt-1 text-sm text-[var(--color-text-secondary)]">
            Read-only oversight built from existing records. Figures are grouped by currency and are never converted or combined.
          </p>
        </div>
      </header>

      <nav aria-label="Report areas" className="-mx-1 overflow-x-auto pb-1">
        <div className="flex min-w-max gap-2 px-1">
          {tabs.map((tab) => (
            <button
              key={tab.key}
              type="button"
              onClick={() => setSelectedKey(tab.key)}
              aria-current={activeKey === tab.key ? "page" : undefined}
              className={`min-h-10 whitespace-nowrap rounded-xl px-3 text-sm font-semibold transition-colors ${
                activeKey === tab.key
                  ? "bg-[var(--color-accent)] text-white"
                  : "bg-[var(--color-surface)] text-[var(--color-text-secondary)] hover:text-[var(--color-text)]"
              }`}
            >
              {tab.label}
            </button>
          ))}
        </div>
      </nav>

      {activeKey === "overview" && <OverviewPanel {...controls} />}

      {activeKey === "exceptions" && <ExceptionsPanel {...controls} />}

      {activeKey && activeKey !== "overview" && activeKey !== "exceptions" && (
        <DataReportPanel
          key={activeKey}
          report={activeKey}
          config={REPORT_CONFIGS[activeKey as DataReportKey]}
          canExport={canExport}
          {...controls}
        />
      )}
    </div>
  );
}
