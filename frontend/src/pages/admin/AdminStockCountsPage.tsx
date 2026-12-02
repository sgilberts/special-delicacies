import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminStockCountsPage() {
  return (
    <AdminWorkspaceModule
      title="Stock Counts & Audits"
      subtitle="Cycle counts reconciling physical pantry balances against ledger stock."
      rows={[
        { id: 1, primary: "CNT-2026-W48", secondary: "Cold Room & Protein Freezer Audit", metric: "99.4% accuracy", status: "approved", tone: "success" },
      ]}
      columns={["Count #", "Store", "Variance", "Status"]}
    />
  );
}
