import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminSchoolOrdersPage() {
  return (
    <AdminWorkspaceModule
      title="School Meal Orders"
      subtitle="Approve daily campus meal batches and review allergen distributions."
      rows={[
        { id: 1, primary: "SCH-2026-912", secondary: "Ridge International Academy · Lunch Batch", metric: "180 packs · GH₵ 6,250.00", status: "confirmed", tone: "success" },
      ]}
      columns={["Order #", "School", "Batch", "Status"]}
    />
  );
}
