import { Link } from "react-router-dom";
import { ArrowLeft } from "lucide-react";
import CustomerDepositPanel from "@/components/account/CustomerDepositPanel";
import CustomerCreditPanel from "@/components/account/CustomerCreditPanel";

export default function CustomerDepositsPage() {
  return (
    <div className="mx-auto max-w-4xl space-y-6 px-4 py-8 md:py-10">
      <Link to="/account" className="inline-flex items-center gap-2 text-sm font-bold no-underline text-[var(--color-accent)] hover:underline">
        <ArrowLeft className="h-4 w-4" /> Back to account
      </Link>
      <div>
        <h1 className="font-display text-2xl sm:text-3xl font-extrabold text-[var(--color-text)]">Deposits &amp; Customer Credit</h1>
        <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Fund advance dining or catering deposits and review available credit.</p>
      </div>
      <CustomerCreditPanel />
      <CustomerDepositPanel />
    </div>
  );
}
