import type { AuditEntry, CrmAttribution, CrmCatalogItem, CrmContact, CrmLeadProfile, EmployeeDetails, EmployeeSession, OrganizationBulkSetupBatch, OrganizationBulkSetupRow, Role, Structure, StructureItem, WorkspaceDashboard } from "./api";
import { defaultEmployee, fixtureEmployees, organization as fixtureOrganization } from "./fixture";
import fixture from "../../../fixtures/phase0.json";

type Employee = Omit<EmployeeDetails, "branch_id"> & { branch_id: string | null };
type Lead = Omit<CrmLeadProfile, "meta" | "contact_name" | "branch" | "owner" | "version" | "owner_id" | "team_id">
  & { ownerId: string | null; created_at: string; version: number; owner_id: string | null; team_id: string | null };
type Input = Record<string, unknown>;
type Page = { page: number; query: URLSearchParams };

const id = () => crypto.randomUUID();
const ago = (days: number) => new Date(Date.now() - days * 86_400_000).toISOString();
const structure: Structure = {
  organization: { ...fixtureOrganization, revision: 1 },
  branches: fixture.branches.map((branch) => ({ ...branch, revision: 1 })),
  departments: fixture.branches.map((branch) => ({ id: branch.id + "-service", branch_id: branch.id, name: "Customer service", revision: 1 })),
  teams: fixture.teams.map((team) => ({ ...team, department_id: team.branch_id + "-service", revision: 1 })),
};
const people: Employee[] = fixtureEmployees.map((member) => ({
  id: member.id, name: member.name, role: member.role, branch_id: member.branch_id, team_id: member.team_id,
  extension: member.extension, email: `${member.id}@example.test`, endpoint: null, manual_dial_enabled: false, revision: 1,
  status: member.active ? "active" : "offboarded",
  memberships: [{ role: member.role, branch_id: member.branch_id, team_id: member.team_id,
    started_at: ago(60), ended_at: member.active ? null : ago(14) }],
}));
const roles: Role[] = ["super_admin", "branch_admin", "team_leader", "employee"];
const permissions: Record<Role, EmployeeSession["permissions"]> = {
  super_admin: ["structure.read", "organization.manage", "branches.manage", "teams.manage", "workforce.manage", "governance.manage", "governance.audit.read", "crm.intake"],
  branch_admin: ["structure.read", "teams.manage", "workforce.manage", "crm.intake"],
  team_leader: ["structure.read"],
  employee: [],
};
const catalog: CrmCatalogItem[] = [
  { id: "new", kind: "stage", label: "New enquiry", options: { initial: true, next: ["qualified"] } },
  { id: "qualified", kind: "stage", label: "Qualified", options: { next: ["new"] } },
  { id: "reached", kind: "disposition", label: "Customer reached", options: {} },
  { id: "referral", kind: "source", label: "Referral", options: {} },
  { id: "service", kind: "campaign", label: "Service follow-up", options: {} },
].map((item) => ({ ...item, branch_id: null, revision: 1, archived: false }) as CrmCatalogItem);
const contacts: Omit<CrmContact, "branch">[] = [
  { id: "casey", name: "Casey Morgan", branch_id: "bengaluru" },
  { id: "sam", name: "Sam Patel", branch_id: "bengaluru" },
  { id: "jules", name: "Jules Shah", branch_id: "pune" },
];
const leads: Lead[] = [0, 1, 1, 3, 4, 6, 6, 8, 10, 12].map((days, index) => {
  const contact = contacts[index % contacts.length];
  const title = ["Follow up on onboarding", "Review renewal options", "Confirm service request", "Schedule a callback", "Discuss support coverage"][index % 5];
  return { id: `sample-enquiry-${index + 1}`, title, contact_id: contact.id, branch_id: contact.branch_id,
    ownerId: ["neha", "rohan", "sana"][index % 3], created_at: ago(days), catalog_revision: 1,
    version: 1, owner_id: ["neha", "rohan", "sana"][index % 3], team_id: null,
    attribution: { stage: catalog[0], source: catalog[3] },
    timeline: [{ id: `sample-event-${index + 1}`, kind: "lead.created", actor_name: "Anika Rao", note: null, attribution: null, occurred_at: ago(days) }],
  };
});
const audit: AuditEntry[] = [{ id: "sample-audit", actor_employee_id: "anika", actor_role: "super_admin", action: "employee.offboarded",
  target_employee_id: "tara", target_type: "employee", target_id: "tara", reason: "Sample employee offboarding", occurred_at: ago(14),
  scope: { organization_id: structure.organization.id, branch_id: "bengaluru", team_id: "blr-intake" },
}];
const bulkSetupBatches: (OrganizationBulkSetupBatch & { rows: OrganizationBulkSetupRow[] })[] = [];
let selected: string | null = defaultEmployee;

function data(payload: unknown, status = 200) { return Response.json({ data: payload }, { status }); }
function noContent() { return new Response(null, { status: 204 }); }
function error(status: number, message: string, code = "VALIDATION_ERROR") { return Response.json({ error: { code, message } }, { status }); }
function missing() { return error(404, "This record is unavailable in the selected demo role."); }
function text(input: Input, key: string) { return typeof input[key] === "string" ? input[key] : ""; }
function person(employeeId: string) { return people.find(({ id }) => id === employeeId); }
function branchName(branch: string | null) { return structure.branches.find(({ id }) => id === branch)?.name ?? null; }
function teamName(team: string | null) { return structure.teams.find(({ id }) => id === team)?.name ?? null; }
function pageOf<T>(rows: T[], page: number) {
  return { data: rows.slice((page - 1) * 25, page * 25), meta: { page, per_page: 25, total: rows.length } };
}
function canReadBranch(actor: Employee, branch: string | null) { return actor.role === "super_admin" || actor.branch_id === branch; }
function directory(actor: Employee) {
  return people.filter((member) => canReadBranch(actor, member.branch_id) &&
    (!actor.team_id || member.team_id === actor.team_id) && (actor.role !== "employee" || member.id === actor.id));
}
function visibleLeads(actor: Employee) {
  return leads.filter((lead) => canReadBranch(actor, lead.branch_id) &&
    (!actor.team_id || person(lead.ownerId ?? "")?.team_id === actor.team_id) && (actor.role !== "employee" || lead.ownerId === actor.id));
}
function scopedStructure(actor: Employee): Structure {
  const teams = structure.teams.filter((row) => canReadBranch(actor, row.branch_id ?? null) && (!actor.team_id || row.id === actor.team_id));
  return { organization: structure.organization, teams, branches: structure.branches.filter((row) => canReadBranch(actor, row.id)),
    departments: structure.departments.filter((row) => canReadBranch(actor, row.branch_id ?? null) &&
      (!actor.team_id || teams.some((team) => team.department_id === row.id))),
  };
}
function dashboard(actor: Employee): WorkspaceDashboard {
  const members = directory(actor);
  const crm = visibleLeads(actor);
  const scope = scopedStructure(actor);
  const timezone = structure.organization.timezone;
  const day = new Intl.DateTimeFormat("sv-SE", { timeZone: timezone, dateStyle: "short" });
  return {
    timezone, people: { total: members.length, active: members.filter((row) => row.status === "active").length,
      invited: members.filter((row) => row.status === "invited").length, offboarded: members.filter((row) => row.status === "offboarded").length,
      roles: roles.map((role) => ({ role, total: members.filter((row) => row.role === role).length })).filter((row) => row.total > 0),
    },
    structure: actor.role === "employee" ? null : { branches: scope.branches.length, departments: scope.departments.length, teams: scope.teams.length },
    enquiries: { total: crm.length, contacts: new Set(crm.map((row) => row.contact_id)).size,
      activity: Array.from({ length: 14 }, (_, index) => {
        const date = day.format(new Date(ago(13 - index)));
        return { date, count: crm.filter((row) => day.format(new Date(row.created_at)) === date).length };
      }),
      recent: crm.slice(0, 6).map((row) => ({ id: row.id, title: row.title, branch: branchName(row.branch_id) ?? "", created_at: row.created_at })),
    },
    operations: {
      leads_in_scope: crm.length,
      unassigned_leads: actor.role === "employee" ? 0 : crm.filter((lead) => !lead.ownerId).length,
      tasks_due_today: 0, overdue_tasks: 0, active_calls: 0, pending_dispositions: 0,
      leads: crm.slice(0, 5).map((lead) => ({ id: lead.id, title: lead.title,
        owner_name: person(lead.ownerId ?? "")?.name ?? null, branch: branchName(lead.branch_id) ?? "",
        created_at: lead.created_at })),
      tasks: [], recent_calls: [],
      calling_health: { calls_today: 0, answered_today: 0, missed_or_failed_today: 0, active_calls: 0, pending_dispositions: 0 },
      alerts: {
        pending_invitations: actor.role === "super_admin" || actor.role === "branch_admin" ? members.filter((row) => row.status === "invited").length : 0,
        open_privacy_requests: 0,
        recent_audit_count: actor.role === "super_admin" ? audit.length : 0,
        recent_audit: actor.role === "super_admin" ? audit.slice(0, 4).map((entry) => ({
          id: entry.id, actor_role: entry.actor_role, action: entry.action, target_type: entry.target_type,
          reason: entry.reason, occurred_at: entry.occurred_at,
        })) : [],
        unread_notifications: 0,
        recent_notifications: [],
      },
      breakdowns: {
        branches: actor.role === "super_admin" ? scope.branches.map((branch) => ({
          id: branch.id, name: branch.name,
          leads_total: crm.filter((lead) => lead.branch_id === branch.id).length,
          unassigned_leads: crm.filter((lead) => lead.branch_id === branch.id && !lead.ownerId).length,
          overdue_tasks: 0, active_calls: 0, calls_today: 0, answered_today: 0, pending_dispositions: 0,
          active_staff: members.filter((member) => member.branch_id === branch.id && member.status === "active").length,
          invited_staff: members.filter((member) => member.branch_id === branch.id && member.status === "invited").length,
        })) : [],
        teams: actor.role === "super_admin" || actor.role === "branch_admin" ? scope.teams.map((team) => ({
          id: team.id, name: team.name, branch_id: team.branch_id ?? "",
          member_count: members.filter((member) => member.team_id === team.id).length,
          leads_total: crm.filter((lead) => person(lead.ownerId ?? "")?.team_id === team.id).length,
          unassigned_leads: 0, overdue_tasks: 0, active_calls: 0, pending_dispositions: 0,
        })) : [],
        members: actor.role === "team_leader" || actor.role === "branch_admin" ? members
          .filter((member) => member.role === "employee" || member.role === "team_leader")
          .map((member) => ({
            employee_id: member.id, name: member.name, role: member.role, team_id: member.team_id,
            assigned_leads: crm.filter((lead) => lead.ownerId === member.id).length,
            open_tasks: 0, overdue_tasks: 0, pending_dispositions: 0, calls_today: 0, answered_today: 0,
          })) : [],
      },
    },
  };
}

function recordAudit(actor: Employee, action: string, target: AuditEntry["target_type"], targetId: string, reason: string) {
  audit.unshift({ id: id(), actor_role: actor.role, actor_employee_id: actor.id, action, target_type: target, target_id: targetId,
    target_employee_id: target === "employee" ? targetId : null, reason, occurred_at: ago(0),
    scope: { organization_id: structure.organization.id, branch_id: actor.branch_id, team_id: actor.team_id },
  });
}

function stripRows(batch: OrganizationBulkSetupBatch & { rows: OrganizationBulkSetupRow[] }): OrganizationBulkSetupBatch {
  return {
    id: batch.id,
    filename: batch.filename,
    format: batch.format,
    status: batch.status,
    totals: batch.totals,
    summary: batch.summary,
    result: batch.result,
    expires_at: batch.expires_at,
    committed_at: batch.committed_at,
    created_at: batch.created_at,
    created_by_name: batch.created_by_name,
  };
}

function bulkSetupResponse(actor: Employee, method: string, parts: string[], page: number, body: RequestInit["body"]) {
  if (actor.role !== "super_admin") return missing();
  const [, batchId, sub] = parts;
  if (!batchId && method === "GET") {
    return Response.json(pageOf(bulkSetupBatches.map(stripRows), page));
  }
  if (!batchId && method === "POST") {
    const file = body instanceof FormData ? body.get("file") : null;
    const filename = file instanceof File ? file.name : "organization-setup.csv";
    const batch: OrganizationBulkSetupBatch & { rows: OrganizationBulkSetupRow[] } = {
      id: id(),
      filename,
      format: filename.toLowerCase().endsWith(".xlsx") ? "xlsx" : "csv",
      status: "preview",
      totals: { total: 1, accepted: 1, update: 0, structure_only: 0, unchanged: 0, duplicate: 0, rejected: 0 },
      summary: { branches_to_create: 1, departments_to_create: 1, teams_to_create: 1, workers_to_invite: 1, workers_to_update: 0 },
      result: null,
      expires_at: new Date(Date.now() + 86_400_000).toISOString(),
      created_at: ago(0),
      created_by_name: actor.name,
      rows: [{
        id: id(), row_number: 2, status: "accepted", action: "create_worker", errors: [],
        payload: {
          branch: "Sample Hub", department: "Operations", team: "Support Team",
          worker_name: "Sample Worker", worker_email: "sample@example.test", role: "employee",
          call_endpoint: "+919876543210", extension: "4310",
          restrictions: { scope: "own_work_only", mfa_required: false, denied_permissions: ["branches.manage"], summary: "Own-work only" },
          access_points: ["workspace.read", "directory.read", "crm.read", "telephony.call"],
        },
      }],
    };
    bulkSetupBatches.unshift(batch);
    return data({ ...stripRows(batch), replayed: false }, 201);
  }
  const batch = bulkSetupBatches.find((item) => item.id === batchId);
  if (!batch) return missing();
  if (sub === "rows" && method === "GET") return Response.json(pageOf(batch.rows, page));
  if (sub === "commit" && method === "POST") {
    if (batch.status === "committed") return data({ ...batch, replayed: true });
    batch.status = "committed";
    batch.committed_at = ago(0);
    batch.result = {
      branches_created: 1, branches_updated: 0, departments_created: 1, departments_updated: 0,
      teams_created: 1, teams_updated: 0, workers_invited: 1, workers_updated: 0, skipped: 0, total_rows: batch.rows.length,
    };
    return data({ ...batch, replayed: false, invitations: [] });
  }
  return data({ ...batch, expired: false });
}

function structureResponse(actor: Employee, method: string, [kind, target]: string[], input: Input, parts: string[], page: number, body: RequestInit["body"]) {
  if (kind === "bulk-setup") return bulkSetupResponse(actor, method, parts, page, body);
  if (!permissions[actor.role].includes("structure.read")) return missing();
  if (method === "GET" && !kind) return data(scopedStructure(actor));
  if (!kind && method === "PATCH" && actor.role === "super_admin") {
    const timezone = text(input, "timezone");
    try { new Intl.DateTimeFormat(undefined, { timeZone: timezone }); } catch { return error(422, "Enter a valid IANA time zone."); }
    Object.assign(structure.organization, { name: text(input, "name"), timezone, revision: structure.organization.revision + 1 });
    recordAudit(actor, "organization.updated", "organization", structure.organization.id, text(input, "reason"));
    return noContent();
  }
  if (kind !== "branches" && kind !== "departments" && kind !== "teams") return missing();
  const rows = structure[kind];
  const existing = rows.find((row) => row.id === target);
  const branch = kind === "branches" ? target : existing?.branch_id ?? text(input, "branch_id");
  const allowed = kind === "branches" ? actor.role === "super_admin" : permissions[actor.role].includes("teams.manage") && canReadBranch(actor, branch);
  if (!allowed) return missing();
  if (method === "POST") {
    const row: StructureItem = { id: id(), name: text(input, "name"), revision: 1,
      ...(kind !== "branches" ? { branch_id: branch } : {}), ...(kind === "teams" ? { department_id: text(input, "department_id") || null } : {}) };
    rows.push(row);
    recordAudit(actor, kind + ".created", kind, row.id, text(input, "reason"));
    return data({ id: row.id }, 201);
  }
  if (!existing) return missing();
  if (method === "DELETE") {
    const linked = people.some((row) => kind === "branches" ? row.branch_id === target : kind === "teams" && row.team_id === target) ||
      structure.teams.some((row) => kind === "departments" ? row.department_id === target : kind === "branches" && row.branch_id === target) ||
      (kind === "branches" && structure.departments.some((row) => row.branch_id === target));
    if (linked) return error(409, "This record still has linked records.", "STRUCTURE_IN_USE");
    rows.splice(rows.indexOf(existing), 1);
  } else if (method === "PATCH") {
    Object.assign(existing, { name: text(input, "name"), revision: existing.revision + 1 });
    if (kind === "teams") existing.department_id = text(input, "department_id") || null;
  }
  recordAudit(actor, kind + (method === "DELETE" ? ".deleted" : ".updated"), kind, target, text(input, "reason"));
  return noContent();
}

function invite(input: Input, role: Role): Employee {
  const branch = text(input, "branch_id") || null;
  const team = text(input, "team_id") || null;
  const member: Employee = { id: id(), name: text(input, "name"), email: text(input, "email"), role, branch_id: branch, team_id: team,
    endpoint: text(input, "endpoint") || null, manual_dial_enabled: input.manual_dial_enabled === true,
    extension: String(4300 + people.length), status: "invited", revision: 1,
    memberships: [{ branch_id: branch, team_id: team, role, started_at: ago(0), ended_at: null }],
  };
  people.push(member);
  return member;
}

function workforceResponse(actor: Employee, method: string, [category, target, action]: string[], page: number, input: Input) {
  if (!permissions[actor.role].includes("workforce.manage")) return missing();
  const scope = scopedStructure(actor);
  const allowedRoles: Role[] = actor.role === "super_admin" ? ["branch_admin", "team_leader", "employee"] : ["team_leader", "employee"];
  if (category === "options") return data({ branches: scope.branches, teams: scope.teams, roles: allowedRoles, team_required_roles: ["team_leader", "employee"] });
  const managed = directory(actor).filter((row) => allowedRoles.includes(row.role));
  if (method === "GET" && !target) return Response.json(pageOf(managed, page));
  if (method === "POST" && !target) {
    const role = text(input, "role") as Role;
    if (!allowedRoles.includes(role) || !canReadBranch(actor, text(input, "branch_id"))) return missing();
    const member = invite(input, role);
    recordAudit(actor, "employee.invited", "employee", member.id, "Demo invitation");
    return data({ id: member.id }, 201);
  }
  const member = managed.find(({ id }) => id === target);
  if (!member) return missing();
  if (method === "GET") return data(member);
  if (action === "resend") return noContent();
  if (action === "deactivate") {
    member.status = "offboarded";
    const membership = member.memberships.at(-1);
    if (membership) membership.ended_at = ago(0);
  } else {
    const role = text(input, "role") as Role;
    const branch_id = text(input, "branch_id");
    const team_id = text(input, "team_id") || null;
    if (!allowedRoles.includes(role) || !canReadBranch(actor, branch_id)) return missing();
    if (role !== member.role || branch_id !== member.branch_id || team_id !== member.team_id) {
      const previous = member.memberships.at(-1);
      if (previous) previous.ended_at = ago(0);
      member.memberships.push({ role, branch_id, team_id, started_at: ago(0), ended_at: null });
    }
    Object.assign(member, { name: text(input, "name"), role, branch_id, team_id, endpoint: text(input, "endpoint") || null,
      manual_dial_enabled: input.manual_dial_enabled === true });
  }
  member.revision++;
  recordAudit(actor, action === "deactivate" ? "employee.offboarded" : "employee.updated", "employee", member.id, text(input, "reason"));
  return noContent();
}

function governanceResponse(actor: Employee, method: string, [category, target, action]: string[], { page, query }: Page, input: Input) {
  if (actor.role !== "super_admin") return missing();
  if (category === "audit") return Response.json(pageOf(audit.filter((row) => !query.get("target_employee_id") || row.target_employee_id === query.get("target_employee_id")), page));
  const admins = people.filter((row) => row.role === "super_admin");
  if (method === "GET") return Response.json(pageOf(admins.map(({ id, name, email, revision, status }) => ({ id, name, email, revision,
    status: status === "active" ? "ready" : status === "offboarded" ? "deactivated" : "invited",
  })), page));
  if (!target) {
    const member = invite(input, "super_admin");
    recordAudit(actor, "administrator.invited", "employee", member.id, text(input, "reason"));
    return data({ id: member.id }, 201);
  }
  const admin = admins.find(({ id }) => id === target);
  if (!admin) return missing();
  if (action === "deactivate") {
    if (admin.id === actor.id || admins.filter((row) => row.status === "active").length < 2) return error(409, "Keep an active Super Admin in the demo.");
    admin.status = "offboarded";
    admin.revision++;
  }
  recordAudit(actor, action === "deactivate" ? "administrator.deactivated" : "administrator.invitation_resent", "employee", admin.id, text(input, "reason"));
  return noContent();
}

function crmResponse(actor: Employee, method: string, [category, target, action]: string[], { page, query }: Page, input: Input) {
  const crm = visibleLeads(actor);
  const canManage = permissions[actor.role].includes("crm.intake");
  const branch = query.get("branch_id") ?? actor.branch_id;
  if (category === "catalog" || category === "catalog-settings") {
    if (!canManage || !canReadBranch(actor, branch)) return missing();
    const items = catalog.filter((row) => !row.branch_id || row.branch_id === branch);
    if (category === "catalog") {
      const stage = query.get("from_stage_id");
      return data({ items: items.filter((row) => !row.archived), version: "demo", stage_targets: stage ? catalog.find(({ id }) => id === stage)?.options.next ?? [] : [] });
    }
    if (method === "GET") return data(items);
    if (method === "POST") {
      const created: CrmCatalogItem = { id: id(), kind: text(input, "kind") as CrmCatalogItem["kind"], label: text(input, "label"),
        branch_id: text(input, "branch_id") || null, archived: false, revision: 1, options: input.options as CrmCatalogItem["options"] };
      if (!canReadBranch(actor, created.branch_id)) return missing();
      catalog.push(created);
      return data({ id: created.id }, 201);
    }
    const item = items.find((row) => row.id === target && canReadBranch(actor, row.branch_id));
    if (!item) return missing();
    Object.assign(item, { label: text(input, "label"), archived: input.archived === true, options: input.options, revision: item.revision + 1 });
    return data({ id: item.id });
  }
  if (category === "owners") {
    const search = (query.get("q") ?? "").toLowerCase();
    if (!canManage || !canReadBranch(actor, branch)) return missing();
    return Response.json(pageOf(people.filter((row) => row.branch_id === branch && !!row.team_id && row.status === "active" && row.name.toLowerCase().includes(search)), page));
  }
  if (category === "contacts") {
    const visible = contacts.filter((row) => crm.some((lead) => lead.contact_id === row.id)).map((row) => ({ ...row, branch: branchName(row.branch_id) ?? "" }));
    if (!target) {
      const search = (query.get("q") ?? "").toLowerCase();
      return Response.json(pageOf(visible.filter((row) => row.name.toLowerCase().includes(search)), page));
    }
    const contact = visible.find(({ id }) => id === target);
    if (!contact) return missing();
    const matches = pageOf(crm.filter((row) => row.contact_id === target).map(({ id, title, created_at }) => ({ id, title, created_at })), page);
    return data({ ...contact, leads: matches.data, meta: matches.meta });
  }
  if (category !== "leads") return missing();
  const currentTime = ago(0);
  const pick = (key: string) => catalog.find(({ id }) => id === text(input, key));
  if (method === "POST" && !target && canManage) {
    const branch_id = text(input, "branch_id");
    if (!canReadBranch(actor, branch_id)) return missing();
    const existing = text(input, "contact_id");
    if (existing && !contacts.some((row) => row.id === existing && row.branch_id === branch_id)) return missing();
    const contact_id = existing || id();
    if (!existing) contacts.push({ id: contact_id, name: text(input, "name"), branch_id });
    const stage = pick("stage_id") ?? catalog.find((row) => row.kind === "stage" && row.options.initial);
    const attribution: CrmAttribution = { stage, source: pick("source_id"), campaign: pick("campaign_id") };
    const owner = text(input, "owner_id") || null;
    const lead: Lead = { id: id(), title: text(input, "title"), contact_id, branch_id, ownerId: owner, created_at: currentTime,
      version: 1, owner_id: owner, team_id: null,
      catalog_revision: 1, attribution, timeline: [{ id: id(), kind: "lead.created", attribution, actor_name: actor.name, note: null, occurred_at: currentTime }] };
    leads.unshift(lead);
    return data({ id: lead.id, contact_id }, 201);
  }
  const lead = crm.find(({ id }) => id === target);
  if (!lead) return missing();
  if (method === "GET") {
    const timeline = pageOf(lead.timeline, page);
    return data({ ...lead, owner: person(lead.ownerId ?? "")?.name ?? null, branch: branchName(lead.branch_id),
      contact_name: contacts.find((row) => row.id === lead.contact_id)?.name, timeline: timeline.data, meta: timeline.meta });
  }
  if (!canManage) return missing();
  if (action === "attribution") {
    lead.attribution = { ...lead.attribution, stage: pick("stage_id") ?? lead.attribution?.stage, disposition: pick("disposition_id") ?? lead.attribution?.disposition };
    lead.catalog_revision++;
  }
  lead.timeline.unshift({ id: id(), actor_name: actor.name, occurred_at: currentTime, note: text(input, "note") || null,
    attribution: action === "attribution" ? lead.attribution : null, kind: action === "attribution" ? "lead.attribution_changed" : "note.added" });
  return data({ saved: true });
}

/** In-memory sample data only. This module is loaded by the GitHub Pages export. */
export function previewResponse(path: string, options: RequestInit) {
  const url = new URL(path, "https://example.test");
  const [area, ...parts] = url.pathname.slice("/api/v1/".length).split("/").map(decodeURIComponent);
  const method = options.method ?? "GET";
  const input: Input = typeof options.body === "string" ? JSON.parse(options.body) : {};
  const page = Math.max(1, Number(url.searchParams.get("page")) || 1);
  if (area === "demo" && parts[0] === "session" && method === "POST") {
    const member = person(text(input, "employee_id"));
    if (!member || member.status !== "active") return missing();
    selected = member.id;
    return noContent();
  }
  if (area === "session" && method === "DELETE") { selected = null; return noContent(); }
  if (area === "identity") return error(403, "Account emails and password changes require the live workspace.");
  const actor = person(selected ?? "");
  if (!actor) return error(401, "Choose a sample role to continue.");
  if (area === "me") {
    const session: EmployeeSession = { employee_id: actor.id, name: actor.name, role: actor.role, mfa_enrollment_required: false,
      scope: { organization_id: structure.organization.id, organization_name: structure.organization.name, branch_id: actor.branch_id,
        branch_name: branchName(actor.branch_id), team_id: actor.team_id, team_name: teamName(actor.team_id) },
      permissions: ["workspace.read", "directory.read", "crm.read", ...permissions[actor.role]],
    };
    return data(session);
  }
  if (area === "dashboard") return data(dashboard(actor));
  if (area === "workspace") return Response.json(pageOf(directory(actor).map((row) => ({ employee_id: row.id, name: row.name, role: row.role,
    branch: branchName(row.branch_id), team: teamName(row.team_id), extension: row.extension, active: row.status !== "offboarded",
  })), page));
  if (area === "organization") return structureResponse(actor, method, parts, input, parts, page, options.body);
  if (area === "workforce") return workforceResponse(actor, method, parts, page, input);
  if (area === "governance") return governanceResponse(actor, method, parts, { page, query: url.searchParams }, input);
  if (area === "crm") return crmResponse(actor, method, parts, { page, query: url.searchParams }, input);
  return missing();
}
