import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminWeeklyMenusPage() {
  return (
    <AdminWorkspaceModule
      title="Weekly Meal Cycles"
      subtitle="Publish weekday menu rotations for corporate and school meal subscribers."
      rows={[
        { id: 1, primary: "Week 48 · Corporate Executive", secondary: "Jollof Rice, Banku & Tilapia, Waakye, Kelewele Bowls", metric: "Mon – Fri", status: "published", tone: "success" },
        { id: 2, primary: "Week 48 · School Nutrition Plan", secondary: "Balanced protein, grains, seasonal fruit", metric: "Mon – Fri", status: "published", tone: "success" },
      ]}
      columns={["Cycle", "Included Dishes", "Days", "Status"]}
    />
  );
}
