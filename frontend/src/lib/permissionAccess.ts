export function hasAnyPermission(
  userPermissions: string[] = [],
  requiredPermissions: string[] = [],
  roles: string[] = [],
): boolean {
  if (roles.includes("super-admin")) return true;
  if (requiredPermissions.length === 0) return true;
  return requiredPermissions.some((permission) => userPermissions.includes(permission));
}

export function getStaffSecurityVisibility(userPermissions: string[] = []) {
  return {
    staffAccounts:
      userPermissions.includes("staff.view") || userPermissions.includes("staff.manage"),
    rolesAndPermissions: userPermissions.includes("roles.manage"),
  };
}
