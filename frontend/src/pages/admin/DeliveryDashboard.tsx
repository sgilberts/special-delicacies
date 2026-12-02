import { OrderQueueWorkspace } from "./AdminOrdersPage";

export default function DeliveryDashboard() {
  return (
    <OrderQueueWorkspace
      title="Delivery Operations Dashboard"
      subtitle="Track delivery dispatches, rider handoffs, and doorstep confirmations."
      filterType="delivery"
    />
  );
}
