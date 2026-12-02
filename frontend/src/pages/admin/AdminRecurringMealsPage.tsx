import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminRecurringMealsPage() {
  return (
    <AdminWorkspaceModule
      title="Recurring Meal Schedules"
      subtitle="Automated weekday occurrences generated from active corporate and school meal contracts."
      rows={[
        { id: 1, primary: "REC-MON-GC", secondary: "Gold Coast Ventures · Monday Executive Jollof", metric: "45 packs", status: "scheduled", tone: "info" },
        { id: 2, primary: "REC-MON-RIA", secondary: "Ridge International Academy · Monday Lunch", metric: "180 packs", status: "in_production", tone: "warning" },
      ]}
      columns={["Occurrence", "Contract Programme", "Quantity", "Status"]}
    />
  );
}
