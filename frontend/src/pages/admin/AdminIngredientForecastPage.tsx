import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminIngredientForecastPage() {
  return (
    <AdminWorkspaceModule
      title="Ingredient Demand Forecast"
      subtitle="Projected 14-day ingredient consumption based on reservations, delivery velocity, and contracts."
      rows={[
        { id: 1, primary: "Jasmine Rice", secondary: "Next 14 days projected usage", metric: "190 kg", status: "stocked", tone: "success" },
        { id: 2, primary: "Fresh Tilapia", secondary: "Next 14 days projected usage", metric: "145 kg", status: "order_soon", tone: "warning" },
      ]}
      columns={["Ingredient", "Horizon", "Projected Usage", "Readiness"]}
    />
  );
}
