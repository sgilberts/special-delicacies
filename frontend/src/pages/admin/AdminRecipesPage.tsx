import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminRecipesPage() {
  return (
    <AdminWorkspaceModule
      title="Standardised Recipes"
      subtitle="Chef-approved ingredient bills of material, yield portions, and prep costing."
      rows={[
        { id: 1, primary: "RCP-001 · Smoky Party Jollof & Grilled Chicken", secondary: "Yield: 10 portions · Prep: 45m", metric: "GH₵ 34.50 / portion", status: "published", tone: "success" },
        { id: 2, primary: "RCP-002 · Banku & Whole Grilled Tilapia", secondary: "Yield: 1 portion · Prep: 25m", metric: "GH₵ 48.00 / portion", status: "published", tone: "success" },
        { id: 3, primary: "RCP-003 · Spiced Ginger Sobolo (10L)", secondary: "Yield: 25 bottles · Prep: 30m", metric: "GH₵ 6.20 / bottle", status: "published", tone: "success" },
      ]}
      columns={["Recipe", "Yield & Time", "Unit Cost", "Status"]}
    />
  );
}
