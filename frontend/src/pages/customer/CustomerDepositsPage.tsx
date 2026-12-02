import { Link } from "react-router-dom";
import { ArrowLeft } from "lucide-react";
import CustomerDepositPanel from "@/components/account/CustomerDepositPanel";
import PageHeader from "@/components/public/PageHeader";

export default function CustomerDepositsPage() {
  return (
    <div>
      <PageHeader
        eyebrow="Your account"
        title="Deposits & advances"
        subtitle="Start a deposit for yourself or an organisation you manage finances for, and follow every payment to its verified status."
        align="start"
        actions={
          <Link to="/account" className="sd-btn sd-btn--ghost sd-btn--sm">
            <ArrowLeft size={15} aria-hidden="true" /> Back to account
          </Link>
        }
      />
      <div className="sd-container py-8 sm:py-10">
        <CustomerDepositPanel />
      </div>
    </div>
  );
}
