import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminIngredientRequirementsPage() {
  return (
    <AdminWorkspaceModule
      title="Ingredient Requirements"
      subtitle="Aggregated kitchen ingredient demand calculated from scheduled production runs."
      rows={[
        { id: 1, primary: "Jasmine Rice", secondary: "Corporate + School + Catering runs", metric: "42 kg needed", status: "covered", tone: "success" },
        { id: 2, primary: "Fresh Tilapia", secondary: "A La Carte + Dinner Reservations", metric: "35 kg needed", status: "shortfall_7kg", tone: "warning" },
      ]}
      columns={["Ingredient", "Demand Source", "Required", "Coverage"]}
    />
  );
}
