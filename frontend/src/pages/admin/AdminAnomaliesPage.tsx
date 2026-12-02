import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminAnomaliesPage() {
  return (
    <AdminWorkspaceModule
      title="Operational Anomalies"
      subtitle="Automated variance alerts for stock shrinkage, delayed tickets, or payment mismatches."
      rows={[
        { id: 1, primary: "Cold Room Tilapia Par Threshold", secondary: "Balance (28 kg) dipped below par (35 kg)", metric: "-7 kg buffer", status: "open", tone: "warning" },
      ]}
      columns={["Alert", "Context", "Variance", "Status"]}
    />
  );
}
