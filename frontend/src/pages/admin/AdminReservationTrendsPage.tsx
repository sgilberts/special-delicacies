import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminReservationTrendsPage() {
  return (
    <AdminWorkspaceModule
      title="Reservation & Event Trends"
      subtitle="Booking lead times, seating zone utilisation, and private dining enquiry conversion."
      rows={[
        { id: 1, primary: "Main Dining Room", secondary: "Avg party size: 4 guests", metric: "84% utilisation", status: "healthy", tone: "success" },
        { id: 2, primary: "Private Chef Room", secondary: "Avg party size: 12 guests", metric: "70% utilisation", status: "healthy", tone: "info" },
      ]}
      columns={["Seating Area", "Booking Pattern", "Utilisation", "Status"]}
    />
  );
}
