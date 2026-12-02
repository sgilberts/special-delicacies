import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminStockOperationsPage() {
  return (
    <AdminWorkspaceModule
      title="Stock Movements & Transfers"
      subtitle="Goods receipts, kitchen store issues, wastage logs, and inter-store transfers."
      rows={[
        { id: 1, primary: "MOV-2026-881 · Store → Main Kitchen", secondary: "Issued 3 bags Rice + 12 kg Chicken", metric: "-15 units", status: "posted", tone: "info" },
        { id: 2, primary: "GRN-2026-204 · Dry Store Receipt", secondary: "Received from Volta Basin Farms", metric: "+10 bags", status: "verified", tone: "success" },
      ]}
      columns={["Movement", "Route / Notes", "Quantity", "Status"]}
    />
  );
}
