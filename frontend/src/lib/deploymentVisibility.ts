/**
 * Where Deployment Settings lives and who may operate it.
 *
 * The page is part of the public website: anyone may open it while deployment
 * management is enabled, and the footer links to it. Running its operations
 * still needs a Super Administrator, which the backend enforces on every
 * endpoint — hiding a button is presentation, never authorisation.
 */
export const DEPLOYMENT_ROUTE = "/deployment-settings";

/** Broadcast when a Super Administrator changes the availability switch. */
export const DEPLOYMENT_AVAILABILITY_EVENT = "deployment-management-updated";

export function isSuperAdmin(roles: readonly string[] | null | undefined): boolean {
  return Array.isArray(roles) && roles.includes("super-admin");
}

/** The public page and its footer link exist only while the feature is on. */
export function deploymentAvailable(enabled: boolean | null | undefined): boolean {
  return enabled === true;
}

/** Controls inside the page are offered only to a Super Administrator. */
export function canOperateDeployment(
  enabled: boolean | null | undefined,
  roles: readonly string[] | null | undefined,
): boolean {
  return deploymentAvailable(enabled) && isSuperAdmin(roles);
}
