import { Link } from "react-router-dom";
import { ArrowLeft } from "lucide-react";
import CustomerDepositPanel from "@/components/account/CustomerDepositPanel";
import CustomerCreditPanel from "@/components/account/CustomerCreditPanel";
import PageHeader from "@/components/public/PageHeader";
import { MotionPage } from "@/components/ui/MotionPrimitives";

export default function CustomerDepositsPage() {
  return (
    <div>
      <PageHeader
        eyebrow="Your account"
        title="Deposits & customer credit"
        subtitle="Start a deposit for yourself or an organisation you manage finances for, and review the credit available to your account."
        align="start"
        actions={
          <Link to="/account" className="sd-btn sd-btn--ghost sd-btn--sm">
            <ArrowLeft size={15} aria-hidden="true" /> Back to account
          </Link>
        }
      />
      <MotionPage className="sd-container space-y-6 py-8 sm:py-10">
        <CustomerCreditPanel />
        <CustomerDepositPanel />
      </MotionPage>
    </div>
  );
}
