import { PageHeader, Panel, StatusPill, TableShell, Td, Th } from "@/components/inventory/InventoryUi";

const ROLE_MATRIX = [
  { role: "super-admin", scope: "Unrestricted platform, financials, staff, reporting & intelligence", users: 1 },
  { role: "waiter", scope: "Table service, order confirmation, seating & floor handover", users: 1 },
  { role: "kitchen", scope: "Kitchen queue, KDS pass readiness, and prep completion", users: 1 },
  { role: "delivery-driver", scope: "Assigned delivery runs and doorstep completion", users: 1 },
];

export default function AdminRolesPage() {
  return (
    <div className="space-y-6">
      <PageHeader title="Roles & Permissions" subtitle="Role-based access profiles governing each administrative workspace." />
      <Panel>
        <div className="hidden md:block">
          <TableShell>
            <thead>
              <tr>
                <Th>Role</Th>
                <Th>Capability Scope</Th>
                <Th>Assigned</Th>
              </tr>
            </thead>
            <tbody className="divide-y divide-[var(--color-border)]">
              {ROLE_MATRIX.map((r) => (
                <tr key={r.role} className="hover:bg-[var(--color-surface-secondary)]/50">
                  <Td className="font-mono text-xs font-bold">{r.role}</Td>
                  <Td className="text-[var(--color-text-secondary)]">{r.scope}</Td>
                  <Td>
                    <StatusPill label={`${r.users} active`} tone="info" />
                  </Td>
                </tr>
              ))}
            </tbody>
          </TableShell>
        </div>

        <div className="space-y-2.5 md:hidden">
          {ROLE_MATRIX.map((r) => (
            <div key={r.role} className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/55 p-3.5">
              <div className="flex items-center justify-between gap-2">
                <span className="font-mono text-xs font-bold text-[var(--color-text)]">{r.role}</span>
                <StatusPill label={`${r.users} active`} tone="info" />
              </div>
              <p className="mt-1.5 text-xs leading-relaxed text-[var(--color-text-secondary)]">{r.scope}</p>
            </div>
          ))}
        </div>
      </Panel>
    </div>
  );
}
