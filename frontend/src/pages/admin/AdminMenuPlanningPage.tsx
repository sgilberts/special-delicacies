import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminMenuPlanningPage() {
  return (
    <AdminWorkspaceModule
      title="Menu Planning & Margin Matrix"
      subtitle="Dish popularity paired with recipe food-cost percentage for menu engineering."
      rows={[
        { id: 1, primary: "Smoky Party Jollof & Grilled Chicken", secondary: "High Popularity · 36% Food Cost", metric: "Star Dish", status: "keep_featured", tone: "success" },
        { id: 2, primary: "Banku & Whole Grilled Tilapia", secondary: "High Popularity · 40% Food Cost", metric: "Signature", status: "keep_featured", tone: "success" },
      ]}
      columns={["Menu Item", "Margin Profile", "Classification", "Recommendation"]}
    />
  );
}
