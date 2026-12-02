import { useState } from "react";
import { useAuth } from "@/app/providers/useAuth";
import OverviewPanel from "@/components/admin/reports/OverviewPanel";
import ExceptionsPanel from "@/components/admin/reports/ExceptionsPanel";
import DataReportPanel from "@/components/admin/reports/DataReportPanel";
import { REPORT_CONFIGS } from "@/components/admin/reports/reportConfigs";
import type { ReportKey, ReportPreset } from "@/lib/reports";
import { PageHeader, Tabs } from "@/components/inventory/InventoryUi";

const REPORT_TABS: { key: ReportKey; label: string }[] = [
  { key: "overview", label: "Overview" },
  { key: "exceptions", label: "Exceptions" },
  { key: "catering", label: "Catering" },
  { key: "reservations", label: "Reservations" },
  { key: "delivery", label: "Delivery" },
  { key: "customers", label: "Customers" },
];

export default function AdminReportsPage() {
  const { user } = useAuth();
  const isSuperAdmin = user?.roles?.includes("super-admin") ?? false;
  const canExport = isSuperAdmin || (user?.permissions ?? []).includes("reports.export");

  const [tab, setTab] = useState<ReportKey>("overview");
  const [preset, setPreset] = useState<ReportPreset>("this_month");
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");

  return (
    <div className="space-y-6">
      <PageHeader title="Management Reports" subtitle="Cross-channel operational KPIs, exception monitoring, and auditable activity tables." />

      <Tabs tabs={REPORT_TABS} active={tab} onChange={setTab} />

      {tab === "overview" && (
        <OverviewPanel preset={preset} from={from} to={to} onPreset={setPreset} onFrom={setFrom} onTo={setTo} />
      )}
      {tab === "exceptions" && (
        <ExceptionsPanel preset={preset} from={from} to={to} onPreset={setPreset} onFrom={setFrom} onTo={setTo} />
      )}
      {tab !== "overview" && tab !== "exceptions" && (
        <DataReportPanel
          report={tab}
          config={REPORT_CONFIGS[tab]}
          preset={preset}
          from={from}
          to={to}
          onPreset={setPreset}
          onFrom={setFrom}
          onTo={setTo}
          canExport={canExport}
        />
      )}
    </div>
  );
}
