import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminFinancialCategoriesPage() {
  return (
    <AdminWorkspaceModule
      title="Financial Categories"
      subtitle="Chart-of-accounts groupings for kitchen ingredients, packaging, utilities, and catering."
      rows={[
        { id: 1, primary: "Food & Proteins", secondary: "Direct COGS · Produce, rice, fish, poultry", metric: "COGS", status: "active", tone: "success" },
        { id: 2, primary: "Packaging & Disposables", secondary: "Foil trays, takeaway boxes, tamper seals", metric: "Direct", status: "active", tone: "success" },
        { id: 3, primary: "Fleet & Dispatch Fuel", secondary: "Rider allowances and vehicle upkeep", metric: "Operating", status: "active", tone: "info" },
      ]}
      columns={["Category", "Description", "Classification", "Status"]}
    />
  );
}
