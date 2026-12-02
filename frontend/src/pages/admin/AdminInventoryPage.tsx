import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminInventoryPage() {
  return (
    <AdminWorkspaceModule
      title="Inventory Control"
      subtitle="Live stock balances, cold-store batches, and reorder alerts across kitchens."
      stats={[
        { label: "Tracked SKUs", value: 42, tone: "info" },
        { label: "In Optimal Range", value: 38, tone: "success" },
        { label: "Low Stock Alerts", value: 4, tone: "warning" },
      ]}
      rows={[
        { id: 1, primary: "Jasmine & Basmati Rice (50kg)", secondary: "Dry Store A · Batch #R-409", metric: "14 bags", status: "optimal", tone: "success" },
        { id: 2, primary: "Whole Tilapia (Fresh Catch)", secondary: "Cold Room 1 · Batch #F-112", metric: "28 kg", status: "low_stock", tone: "warning" },
        { id: 3, primary: "Hibiscus Calyces (Sobolo)", secondary: "Beverage Pantry · Batch #B-091", metric: "18 kg", status: "optimal", tone: "success" },
      ]}
      columns={["Stock Item", "Storage & Batch", "On Hand", "Status"]}
      actionLink={{ label: "Stock Items", to: "/admin/inventory/items" }}
    />
  );
}
