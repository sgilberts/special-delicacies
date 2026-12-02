import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminRecipeDetailPage() {
  return (
    <AdminWorkspaceModule
      title="Recipe Specification"
      subtitle="Versioned ingredient quantities, wastage allowance, and plating instructions."
      rows={[
        { id: 1, primary: "Jasmine Rice (Long Grain)", secondary: "Parboiled & seasoned", metric: "1.8 kg / batch", status: "active", tone: "success" },
        { id: 2, primary: "Plum Tomato & Pepper Base", secondary: "Roasted smoky stew reduction", metric: "1.2 L / batch", status: "active", tone: "success" },
      ]}
      columns={["Ingredient", "Prep Note", "Quantity", "Status"]}
      actionLink={{ label: "All Recipes", to: "/admin/recipes" }}
    />
  );
}
