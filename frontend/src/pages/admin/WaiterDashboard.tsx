import { OrderQueueWorkspace } from "./AdminOrdersPage";

export default function WaiterDashboard() {
  return (
    <OrderQueueWorkspace
      title="Waiter Floor Dashboard"
      subtitle="Confirm table and takeaway orders and mark served tables complete."
      filterType="waiter"
    />
  );
}
