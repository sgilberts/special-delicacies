import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminProductionIssuesPage() {
  return (
    <AdminWorkspaceModule
      title="Production Ingredient Issues"
      subtitle="Direct stock releases from pantry stores to scheduled kitchen production batches."
      rows={[
        { id: 1, primary: "ISS-2026-410 · PRD-2026-101", secondary: "Ridge Academy Lunch Run · Rice, Chicken, Oil", metric: "48 kg issued", status: "issued", tone: "success" },
      ]}
      columns={["Issue #", "Production Run", "Released Qty", "Status"]}
    />
  );
}
