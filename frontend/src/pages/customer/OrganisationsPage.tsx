import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, ArrowRight, Building2, GraduationCap } from "lucide-react";
import customerApi from "@/lib/customerApi";

type Org = { id: number; name: string; type: "corporate" | "school"; role: string; status: string };

export default function OrganisationsPage() {
  const [orgs, setOrgs] = useState<Org[]>([]);

  useEffect(() => {
    customerApi.get<{ data: Org[] }>("/customer/organisations").then((res) => setOrgs(res.data.data || []));
  }, []);

  return (
    <div className="mx-auto max-w-4xl space-y-6 px-4 py-8 sm:py-10">
      <Link to="/account" className="inline-flex items-center gap-2 text-sm font-semibold text-[var(--color-accent)] no-underline hover:underline">
        <ArrowLeft className="h-4 w-4" /> Back to account
      </Link>

      <div>
        <p className="text-[11px] font-bold uppercase tracking-[0.2em] text-[var(--color-accent)]">B2B & Campus</p>
        <h1 className="font-display mt-1 text-3xl font-extrabold tracking-tight text-[var(--color-text)]">
          Linked Organisations
        </h1>
      </div>

      <div className="grid gap-4 sm:grid-cols-2">
        {orgs.map((org) => (
          <Link
            key={org.id}
            to={org.type === "school" ? `/account/schools/${org.id}` : `/account/organisations/${org.id}`}
            className="group flex items-center justify-between gap-3 rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-5 text-[var(--color-text)] no-underline shadow-[var(--shadow-sm)] transition-all hover:border-[var(--color-accent)] hover:shadow-[var(--shadow)]"
          >
            <div className="flex items-start gap-3.5 min-w-0">
              <span className="grid h-11 w-11 shrink-0 place-items-center rounded-xl bg-[var(--accent-bg)] text-[var(--color-accent)]">
                {org.type === "school" ? <GraduationCap className="h-5 w-5" /> : <Building2 className="h-5 w-5" />}
              </span>
              <div className="min-w-0">
                <p className="font-display font-bold truncate">{org.name}</p>
                <p className="mt-0.5 text-xs capitalize text-[var(--color-text-secondary)]">
                  {org.type} · Role: {org.role} · {org.status}
                </p>
              </div>
            </div>
            <ArrowRight className="h-4 w-4 shrink-0 text-[var(--color-text-secondary)] transition-transform group-hover:translate-x-0.5 group-hover:text-[var(--color-accent)]" />
          </Link>
        ))}
      </div>
    </div>
  );
}
