import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminFleetPage() {
  return (
    <AdminWorkspaceModule
      title="Delivery Fleet"
      subtitle="Riders, insulated vans, and dispatch readiness across Accra."
      rows={[
        { id: 1, primary: "Kwame Boateng · Motorbike M-104", secondary: "Osu / Labone / Cantonments", metric: "On Duty", status: "available", tone: "success" },
        { id: 2, primary: "Van GR-4410-25 · Catering & Corporate", secondary: "Airport / East Legon", metric: "On Route", status: "in_transit", tone: "info" },
      ]}
      columns={["Driver / Vehicle", "Primary Zone", "Availability", "Status"]}
    />
  );
}
