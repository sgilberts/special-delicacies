import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminStockItemsPage() {
  return (
    <AdminWorkspaceModule
      title="Stock Items Catalogue"
      subtitle="Ingredient master list, unit conversions, and par thresholds."
      rows={[
        { id: 1, primary: "SKU-RICE-01 · Jasmine Rice", secondary: "Unit: Bag (50 kg) · Par: 8 bags", metric: "14 bags", status: "active", tone: "success" },
        { id: 2, primary: "SKU-TIL-02 · Fresh Tilapia", secondary: "Unit: Kg · Par: 35 kg", metric: "28 kg", status: "reorder", tone: "warning" },
        { id: 3, primary: "SKU-PLT-03 · Ripe Plantain", secondary: "Unit: Bunch · Par: 20 bunches", metric: "26 bunches", status: "active", tone: "success" },
      ]}
      columns={["SKU & Item", "Unit & Par", "Current Balance", "Status"]}
    />
  );
}
