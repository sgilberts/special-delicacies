import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { Wallet } from "lucide-react";
import customerApi from "@/lib/customerApi";
import { verificationGate } from "@/lib/verificationGate";

type Entry = { type: string; amount: string; currency: string; reason: string; source_reference: string | null; invoice_number: string | null; actor: string; created_at: string };
type Account = { payer: { type: "customer" | "organisation"; id: number; name: string }; balances: { currency: string; available_balance: string }[]; history: Entry[] };

export default function CustomerCreditPanel() {
  const [accounts, setAccounts] = useState<Account[]>([]);
  const [error, setError] = useState("");
  const [restricted, setRestricted] = useState(false);
  const [loading, setLoading] = useState(true);

  useEffect(() => { customerApi.get<{ data: { accounts: Account[] } }>("/customer/credit").then(response => setAccounts(response.data.data.accounts)).catch(cause => { if (verificationGate(cause)) setRestricted(true); else setError("Credit information is temporarily unavailable."); }).finally(() => setLoading(false)); }, []);

  return (
    <section className="sd-panel">
      <h3 className="sd-headline-sm flex items-center gap-2">
        <Wallet size={17} className="text-[var(--color-accent)]" aria-hidden="true" /> Customer credit
      </h3>
      <p className="sd-body mt-1 text-[var(--color-text-secondary)]">Read-only balances and history for your account and organisations that have granted you financial access.</p>

      {restricted && (
        <p role="status" className="sd-inset mt-3 p-3 text-sm text-[var(--color-text-secondary)]">
          Verify both your email address and telephone number to unlock customer credit.{" "}
          <Link className="font-semibold text-[var(--color-accent)]" to="/account">Go to verification</Link>.
        </p>
      )}
      {error && <p role="alert" className="mt-3 text-sm text-[var(--color-danger)]">{error}</p>}
      {loading && <p role="status" className="mt-3 text-sm text-[var(--color-text-secondary)]">Loading credit information…</p>}
      {!loading && !restricted && !error && accounts.length === 0 && <p className="mt-3 text-sm text-[var(--color-text-secondary)]">No credit history is available.</p>}

      <div className="mt-4 grid gap-4">
        {accounts.map(account => (
          <div key={`${account.payer.type}-${account.payer.id}`} className="sd-inset p-4">
            <div className="flex flex-wrap items-start justify-between gap-3">
              <h4 className="sd-label text-[var(--color-text)]">
                {account.payer.name} <span className="text-xs font-normal text-[var(--color-text-secondary)]">({account.payer.type})</span>
              </h4>
              <div className="flex flex-wrap gap-2">
                {account.balances.map(balance => (
                  <span key={balance.currency} className="sd-chip">{balance.currency} {balance.available_balance}</span>
                ))}
              </div>
            </div>
            {account.history.length > 0 && (
              <ul className="mt-3 divide-y divide-[var(--color-border)]">
                {account.history.map((entry, index) => (
                  <li key={`${entry.type}-${entry.created_at}-${index}`} className="flex flex-wrap justify-between gap-2 py-2 text-sm">
                    <span>
                      {(entry.type === "designation" ? "Credit designated" : entry.type === "credit_note_credit" ? "Credit note issued" : entry.type === "reversal" ? "Credit reversed" : "Credit applied")} · {entry.reason}
                      <small className="block text-[var(--color-text-secondary)]">
                        {entry.source_reference ? `Receipt ${entry.source_reference}` : entry.invoice_number ? `Invoice ${entry.invoice_number}` : ""} · {entry.actor}
                      </small>
                    </span>
                    <span className="font-semibold">{entry.currency} {entry.amount}</span>
                  </li>
                ))}
              </ul>
            )}
          </div>
        ))}
      </div>
    </section>
  );
}
