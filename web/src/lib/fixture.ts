import fixture from "../../../fixtures/phase0.json";
import type { DirectoryMember, DirectoryPage, Role } from "./api";

export const organization = fixture.organization;
export const fixtureEmployees = fixture.employees.map((member) => ({ ...member, role: member.role as Role }));
export const defaultEmployee = "anika";

export const roleLabels: Record<Role, string> = {
  super_admin: "Super Admin",
  branch_admin: "Branch Admin",
  team_leader: "Team Leader",
  employee: "Employee",
};

export function branchName(id: string | null) {
  return fixture.branches.find((branch) => branch.id === id)?.name;
}

export function teamName(id: string | null) {
  return fixture.teams.find((team) => team.id === id)?.name;
}

export function previewDirectory(employeeId: string): DirectoryPage {
  const employee = fixtureEmployees.find((member) => member.id === employeeId);
  if (!employee) return { data: [], meta: { page: 1, per_page: 25, total: 0 } };

  const visible = fixtureEmployees.filter((member) => {
    switch (employee.role) {
      case "super_admin": return true;
      case "branch_admin": return member.branch_id === employee.branch_id;
      case "team_leader": return member.team_id === employee.team_id;
      case "employee": return member.id === employee.id;
    }
  });
  const data: DirectoryMember[] = visible
    .sort((a, b) => a.name.localeCompare(b.name))
    .map((member) => ({
      employee_id: member.id,
      name: member.name,
      role: member.role,
      branch: branchName(member.branch_id) ?? null,
      team: teamName(member.team_id) ?? null,
      extension: member.extension,
      active: member.active,
    }));
  return { data, meta: { page: 1, per_page: 25, total: data.length } };
}
