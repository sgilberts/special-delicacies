import { useEffect, useState } from "react";
import api from "@/lib/api";
import type { AuthUser } from "@/types/api";
import { PageHeader, Panel, StatusPill, TableShell, Td, Th } from "@/components/inventory/InventoryUi";

export default function AdminStaffPage() {
  const [staff, setStaff] = useState<AuthUser[]>([]);

  useEffect(() => {
    api.get<{ data: AuthUser[] }>("/admin/staff").then((res) => setStaff(res.data.data || []));
  }, []);

  return (
    <div className="space-y-6">
      <PageHeader title="Staff Directory" subtitle="Authorised kitchen, floor, delivery, and management team accounts." />
      <Panel>
        <div className="hidden md:block">
          <TableShell>
            <thead>
              <tr>
                <Th>Name</Th>
                <Th>Email</Th>
                <Th>Roles</Th>
                <Th>Status</Th>
              </tr>
            </thead>
            <tbody className="divide-y divide-[var(--color-border)]">
              {staff.map((member) => (
                <tr key={member.id} className="hover:bg-[var(--color-surface-secondary)]/50">
                  <Td className="font-semibold">{member.name}</Td>
                  <Td className="text-[var(--color-text-secondary)]">{member.email}</Td>
                  <Td className="capitalize">{member.roles.join(", ")}</Td>
                  <Td>
                    <StatusPill label={member.is_active ? "Active" : "Disabled"} tone={member.is_active ? "success" : "danger"} />
                  </Td>
                </tr>
              ))}
            </tbody>
          </TableShell>
        </div>

        <div className="space-y-2.5 md:hidden">
          {staff.map((member) => (
            <div key={member.id} className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/55 p-3.5">
              <div className="flex items-start justify-between gap-2">
                <div className="min-w-0">
                  <p className="font-display text-sm font-bold text-[var(--color-text)] truncate">{member.name}</p>
                  <p className="mt-0.5 text-xs text-[var(--color-text-secondary)] truncate">{member.email}</p>
                </div>
                <StatusPill label={member.is_active ? "Active" : "Disabled"} tone={member.is_active ? "success" : "danger"} />
              </div>
              <p className="mt-2 text-xs font-semibold capitalize text-[var(--color-accent)]">
                Role: {member.roles.join(", ")}
              </p>
            </div>
          ))}
        </div>
      </Panel>
    </div>
  );
}
