import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminSchoolProductionPage() {
  return (
    <AdminWorkspaceModule
      title="School Kitchen Production"
      subtitle="Batch kitchen prep counts and nut/allergen-free tray separation."
      rows={[
        { id: 1, primary: "JOB-SCH-401", secondary: "Jollof & Grilled Chicken (Standard + Allergen-Free)", metric: "180 portions", status: "preparing", tone: "warning" },
      ]}
      columns={["Job #", "Menu Run", "Portions", "Stage"]}
    />
  );
}
