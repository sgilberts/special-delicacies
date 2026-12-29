/**
 * Whether the deployment workspace is reachable for a given viewer.
 *
 * The rule is deliberately one function so the navigation link, the page guard
 * and the tests can never drift: deployment management is a feature a Super
 * Administrator switches on, and only a Super Administrator may see it. The
 * backend enforces the same two checks — hiding the link is presentation, never
 * authorisation.
 */
export const DEPLOYMENT_ROUTE = "/admin/deployment";

export function isSuperAdmin(roles: readonly string[] | null | undefined): boolean {
  return Array.isArray(roles) && roles.includes("super-admin");
}

export function deploymentAvailable(
  enabled: boolean | null | undefined,
  roles: readonly string[] | null | undefined,
): boolean {
  return enabled === true && isSuperAdmin(roles);
}
