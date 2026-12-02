import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminProductionForecastPage() {
  return (
    <AdminWorkspaceModule
      title="Production Volume Forecast"
      subtitle="Projected daily kitchen portions across dine-in, delivery, corporate, and school lines."
      rows={[
        { id: 1, primary: "Weekday Lunch Peak (11:30 – 14:30)", secondary: "Main Kitchen + Corporate Line", metric: "290 portions / day", status: "staffed", tone: "success" },
        { id: 2, primary: "Weekend Dinner Grill (18:00 – 22:00)", secondary: "Charcoal Grill & Courtyard", metric: "165 covers / night", status: "peak_load", tone: "info" },
      ]}
      columns={["Window", "Kitchen Station", "Forecast Volume", "Status"]}
    />
  );
}
