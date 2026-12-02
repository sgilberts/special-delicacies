import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminInventoryReportsPage() {
  return (
    <AdminWorkspaceModule
      title="Inventory Valuation & Reports"
      subtitle="Stock valuation, expiry risk, and consumption velocity across ingredients."
      rows={[
        { id: 1, primary: "Dry Pantry Valuation", secondary: "Grains, oils, spices, canned tomatoes", metric: "GH₵ 18,900.00", status: "current", tone: "success" },
        { id: 2, primary: "Cold Room Proteins", secondary: "Tilapia, goat meat, chicken, beef", metric: "GH₵ 14,300.00", status: "current", tone: "info" },
      ]}
      columns={["Valuation Group", "Coverage", "Value", "Status"]}
    />
  );
}
