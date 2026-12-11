import type { Role } from "./api";

export const roleLabels: Record<Role, string> = {
  super_admin: "Super Admin",
  branch_admin: "Branch Admin",
  team_leader: "Team Leader",
  employee: "Employee",
};

export const workspaceTitles: Record<Role, string> = {
  super_admin: "Organization workspace",
  branch_admin: "Branch workspace",
  team_leader: "Team workspace",
  employee: "My workspace",
};

export const roleHomeHash: Record<Role, string> = {
  super_admin: "workspace/super-admin",
  branch_admin: "workspace/branch-admin",
  team_leader: "workspace/team-leader",
  employee: "workspace/my-work",
};
