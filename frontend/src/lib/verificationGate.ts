export function verificationGate(cause: unknown): boolean {
  const res = (cause as { response?: { status?: number; data?: { code?: string; message?: string } } })?.response;
  if (!res) return false;
  if (res.status === 403) {
    const code = res.data?.code ?? "";
    const msg = (res.data?.message ?? "").toLowerCase();
    return code === "VERIFICATION_REQUIRED" || msg.includes("verif");
  }
  return false;
}
