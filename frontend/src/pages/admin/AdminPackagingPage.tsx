import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminPackagingPage() {
  return (
    <AdminWorkspaceModule
      title="Packaging & Labels"
      subtitle="Seal, label, and stage completed meal trays for driver handover."
      rows={[
        { id: 1, primary: "PKG-2026-044", secondary: "Gold Coast Ventures Executive Packs", metric: "45 sealed boxes", status: "ready_for_dispatch", tone: "success" },
      ]}
      columns={["Batch", "Label Spec", "Units", "Status"]}
    />
  );
}
