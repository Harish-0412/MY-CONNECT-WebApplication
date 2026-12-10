"use client";

import { Building2, FileSpreadsheet, Filter, Layers3, Mail, MapPin, Plus, Search, UserPlus, Users, X } from "lucide-react";
import { useEffect, useId, useRef, useState, type FormEvent } from "react";
import {
  api,
  type DirectoryMember,
  type DirectoryPage,
  type EmployeeSession,
  type Structure,
  type StructureItem,
  type StructureKind,
} from "../lib/api";
import { roleLabels } from "../lib/workspace-labels";
import { Feedback, usePanel } from "./management-panel";
import OrganizationBulkSetupPanel from "./organization-bulk-setup";
import styles from "./organization.module.css";

const singular: Record<StructureKind, string> = { branches: "branch", departments: "department", teams: "team" };
const plural: Record<StructureKind, string> = { branches: "Branches", departments: "Departments", teams: "Teams" };
const emptyCopy: Record<StructureKind, string> = {
  branches: "No branches yet. Add a branch to group your departments and teams.",
  departments: "No departments yet. A department groups the teams that do similar work.",
  teams: "No teams yet. A team is where you place the people who work together.",
};
type Editor = { kind: StructureKind | "organization"; item?: StructureItem; remove?: boolean };
type Counts = { branches: number; departments: number; teams: number; people: number };
type StatusFilter = "all" | "active" | "offboarded";

export default function Organization({
  permissions,
  onSessionExpired,
  onChanged,
  directory,
  directoryPending = false,
  onDirectoryPage,
  onManageMember,
  onInviteToScope,
}: {
  permissions: EmployeeSession["permissions"];
  onSessionExpired: () => void;
  onChanged: () => void;
  directory?: DirectoryPage | null;
  directoryPending?: boolean;
  onDirectoryPage?: (page: number) => Promise<void> | void;
  onManageMember?: (employeeId: string) => void;
  onInviteToScope?: (branchId: string, teamId?: string) => void;
}) {
  const panel = usePanel(api.structure, onSessionExpired);
  const [editor, setEditor] = useState<Editor | null>(null);
  const [selectedBranchId, setSelectedBranchId] = useState("");
  const [branchFilter, setBranchFilter] = useState("");
  const [teamFilter, setTeamFilter] = useState("");
  const directoryRef = useRef<HTMLElement>(null);
  const structure = panel.data;

  function open(next: Editor) {
    panel.clear();
    setEditor(next);
  }

  function selectBranchScope(branchId: string) {
    setSelectedBranchId(branchId);
    if (!branchId) {
      setBranchFilter("");
      setTeamFilter("");
      return;
    }
    const branch = structure?.branches.find((item) => item.id === branchId);
    setBranchFilter(branch?.name ?? "");
    setTeamFilter("");
  }

  function viewMembersFor(branchName: string, teamName = "") {
    setBranchFilter(branchName);
    setTeamFilter(teamName);
    const matchingBranch = structure?.branches.find((item) => item.name === branchName);
    setSelectedBranchId(matchingBranch?.id ?? "");
    directoryRef.current?.scrollIntoView({ behavior: "smooth", block: "start" });
  }

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!editor) return;
    const form = new FormData(event.currentTarget);
    const text = (key: string) => String(form.get(key) ?? "").trim();
    const optional = (key: string) => text(key) || null;
    const reason = text("reason");
    const name = text("name");
    const { kind, item, remove } = editor;
    const details = { description: optional("description"), leader_email: optional("leader_email") };
    const capacity = optional("member_capacity");
    await panel.run(async () => {
      if (kind === "organization" && item) {
        await api.updateOrganization({ name, reason, timezone: text("timezone"), revision: item.revision });
      } else if (kind !== "organization") {
        const fields = {
          name, reason, ...details,
          ...(kind === "branches" ? { location: optional("location") } : {}),
          ...(kind === "departments" ? {} : { member_capacity: capacity === null ? null : Number(capacity) }),
          ...(kind === "teams" ? { department_id: optional("department") } : {}),
        };
        if (item && remove) await api.deleteItem(kind, item.id, { reason, revision: item.revision });
        else if (item) await api.updateItem(kind, item.id, { ...fields, revision: item.revision });
        else await api.createItem(kind, { ...fields, ...(kind === "branches" ? {} : { branch_id: text("branch") }) });
      }
      onChanged();
    }, remove ? "Item removed." : "Organization structure saved.", () => setEditor(null));
  }

  const counts: Counts | null = structure ? {
    branches: structure.branches.length,
    departments: structure.departments.length,
    teams: structure.teams.length,
    people: directory?.meta.total ?? structure.teams.reduce((sum, team) => sum + (team.member_count ?? 0), 0),
  } : null;

  const branchNames = structure?.branches.map((item) => item.name) ?? [];
  const teamNames = structure
    ? structure.teams
        .filter((item) => !branchFilter || structure.branches.find((b) => b.id === item.branch_id)?.name === branchFilter)
        .map((item) => item.name)
    : [];
  const canManageMembers = permissions.includes("workforce.manage");
  const canReadDirectory = permissions.includes("directory.read");

  return (
    <section id="organization" aria-labelledby="structure-title" className={styles.board}>
      <header className={styles.intro}>
        <div>
          <p className={styles.eyebrow}>Workspace setup &amp; people</p>
          <h2 id="structure-title">Organization structure</h2>
          <p className={styles.lede}>
            Organize branches, departments, and teams — and browse or manage members across your workspace in one place.
          </p>
        </div>
        <div className={styles.introActions}>
          {canReadDirectory && (
            <a href="#directory" className={styles.jumpLink}>
              <Users size={15} aria-hidden="true" />
              Member directory
            </a>
          )}
          {canManageMembers && (
            <a href="#workforce" className={styles.jumpLink}>
              <UserPlus size={15} aria-hidden="true" />
              Employee management
            </a>
          )}
          {permissions.includes("organization.manage") && (
            <a href="#bulk-setup" className={styles.jumpLink}>
              <FileSpreadsheet size={15} aria-hidden="true" />
              Bulk spreadsheet setup
            </a>
          )}
          {structure && permissions.includes("organization.manage") && (
            <button
              type="button"
              className={styles.quietButton}
              onClick={() => open({ kind: "organization", item: structure.organization })}
            >
              Edit organization
            </button>
          )}
        </div>
      </header>

      <Feedback error={panel.error} notice={panel.notice} />

      {structure && (
        <div className={styles.layout}>
          <article className={styles.identity} aria-label="Organization details">
            <div className={styles.identityTop}>
              <span className={styles.mark} aria-hidden="true"><Building2 size={20} /></span>
              <div>
                <p className={styles.identityLabel}>Organization</p>
                <h3>{structure.organization.name}</h3>
                <p className={styles.identityZone}>Business time zone · {structure.organization.timezone}</p>
              </div>
            </div>
            {counts && (
              <dl className={styles.totals}>
                <div><dt>Branches</dt><dd>{counts.branches}</dd></div>
                <div><dt>Departments</dt><dd>{counts.departments}</dd></div>
                <div><dt>Teams</dt><dd>{counts.teams}</dd></div>
                <div><dt>Members</dt><dd>{counts.people}</dd></div>
              </dl>
            )}
            <ol className={styles.steps}>
              <li data-done={counts?.branches ? "" : undefined}><span>1</span>Create a branch</li>
              <li data-done={counts?.departments ? "" : undefined}><span>2</span>Add departments</li>
              <li data-done={counts?.teams ? "" : undefined}><span>3</span>Add teams</li>
              <li data-done={counts && counts.people > 1 ? "" : undefined}><span>4</span>Invite members</li>
            </ol>
          </article>

          <div className={styles.sections}>
            {structure.branches.length > 0 && (
              <div className={styles.scopeBar} role="region" aria-label="Filter structure by branch">
                <p className={styles.scopeLabel}><Filter size={14} aria-hidden="true" />Scope filter</p>
                <div className={styles.scopePills}>
                  <button
                    type="button"
                    className={styles.scopePill}
                    aria-pressed={selectedBranchId === ""}
                    onClick={() => selectBranchScope("")}
                  >
                    All branches ({structure.branches.length})
                  </button>
                  {structure.branches.map((branch) => (
                    <button
                      key={branch.id}
                      type="button"
                      className={styles.scopePill}
                      aria-pressed={selectedBranchId === branch.id}
                      onClick={() => selectBranchScope(selectedBranchId === branch.id ? "" : branch.id)}
                    >
                      {branch.name}
                    </button>
                  ))}
                </div>
              </div>
            )}

            {(["branches", "departments", "teams"] as const).map((kind) => {
              const manage = permissions.includes(kind === "branches" ? "branches.manage" : "teams.manage");
              const rows = kind !== "branches" && selectedBranchId
                ? structure[kind].filter((item) => item.branch_id === selectedBranchId)
                : structure[kind];

              return (
                <section key={kind} id={`structure-${kind}`} className={styles.section} aria-labelledby={`${kind}-title`}>
                  <div className={styles.sectionHead}>
                    <div>
                      <h3 id={`${kind}-title`}>{plural[kind]} <span className={styles.count}>{rows.length}</span></h3>
                      <p>{hint[kind]}</p>
                    </div>
                    {manage && (
                      <button
                        type="button"
                        className={styles.addButton}
                        disabled={panel.busy || (kind !== "branches" && !structure.branches.length)}
                        title={kind !== "branches" && !structure.branches.length ? "Add a branch first" : undefined}
                        onClick={() => open({ kind })}
                      >
                        <Plus size={16} aria-hidden="true" />
                        Add {singular[kind]}
                      </button>
                    )}
                  </div>
                  {rows.length ? (
                    <ul className={styles.grid}>
                      {rows.map((row) => (
                        <ItemCard
                          key={row.id}
                          kind={kind}
                          row={row}
                          structure={structure}
                          manager={manage}
                          canInvite={canManageMembers && Boolean(onInviteToScope)}
                          canReadDirectory={canReadDirectory}
                          busy={panel.busy}
                          open={open}
                          onViewMembers={viewMembersFor}
                          onInviteToTeam={(branchId, teamId) => onInviteToScope?.(branchId, teamId)}
                        />
                      ))}
                    </ul>
                  ) : (
                    <p className={styles.empty}>
                      {selectedBranchId && structure[kind].length > 0
                        ? `No ${plural[kind].toLowerCase()} in the selected branch yet.`
                        : emptyCopy[kind]}
                    </p>
                  )}
                </section>
              );
            })}
          </div>
        </div>
      )}

      {permissions.includes("organization.manage") && (
        <OrganizationBulkSetupPanel
          onSessionExpired={onSessionExpired}
          onCommitted={() => {
            panel.refresh();
            onChanged();
          }}
        />
      )}

      {canReadDirectory && onDirectoryPage && (
        <MemberDirectory
          ref={directoryRef}
          directory={directory ?? null}
          pending={directoryPending}
          onPage={onDirectoryPage}
          branchOptions={branchNames}
          teamOptions={teamNames}
          branchFilter={branchFilter}
          teamFilter={teamFilter}
          onBranchFilterChange={(value) => {
            setBranchFilter(value);
            setTeamFilter("");
            const match = structure?.branches.find((item) => item.name === value);
            setSelectedBranchId(match?.id ?? "");
          }}
          onTeamFilterChange={setTeamFilter}
          canManageMembers={canManageMembers}
          onManageMember={onManageMember}
          onInviteMember={canManageMembers && onInviteToScope ? () => onInviteToScope(selectedBranchId) : undefined}
        />
      )}

      {structure && editor && (
        <StructureDialog
          editor={editor}
          structure={structure}
          defaultBranchId={selectedBranchId}
          submit={submit}
          busy={panel.busy}
          close={() => setEditor(null)}
        />
      )}
    </section>
  );
}

export function MemberDirectory({
  ref,
  directory,
  pending,
  onPage,
  branchOptions,
  teamOptions,
  branchFilter: controlledBranch,
  teamFilter: controlledTeam,
  onBranchFilterChange,
  onTeamFilterChange,
  canManageMembers = false,
  onManageMember,
  onInviteMember,
}: {
  ref?: React.Ref<HTMLElement>;
  directory: DirectoryPage | null;
  pending: boolean;
  onPage: (page: number) => Promise<void> | void;
  branchOptions?: string[];
  teamOptions?: string[];
  branchFilter?: string;
  teamFilter?: string;
  onBranchFilterChange?: (value: string) => void;
  onTeamFilterChange?: (value: string) => void;
  canManageMembers?: boolean;
  onManageMember?: (employeeId: string) => void;
  onInviteMember?: () => void;
}) {
  const searchId = useId();
  const branchId = useId();
  const teamId = useId();
  const [search, setSearch] = useState("");
  const [localBranch, setLocalBranch] = useState("");
  const [localTeam, setLocalTeam] = useState("");
  const [status, setStatus] = useState<StatusFilter>("all");

  const activeBranch = controlledBranch ?? localBranch;
  const activeTeam = controlledTeam ?? localTeam;
  const setBranch = onBranchFilterChange ?? setLocalBranch;
  const setTeam = onTeamFilterChange ?? setLocalTeam;

  const rows: DirectoryMember[] = directory?.data ?? [];
  const availableBranches = branchOptions?.length
    ? branchOptions
    : Array.from(new Set(rows.map((row) => row.branch).filter((value): value is string => Boolean(value)))).sort();
  const availableTeams = teamOptions?.length
    ? teamOptions
    : Array.from(new Set(
        rows
          .filter((row) => !activeBranch || row.branch === activeBranch)
          .map((row) => row.team)
          .filter((value): value is string => Boolean(value)),
      )).sort();

  const query = search.trim().toLowerCase();
  const filteredRows = rows.filter((row) => {
    if (activeBranch && row.branch !== activeBranch) return false;
    if (activeTeam && row.team !== activeTeam) return false;
    if (status === "active" && !row.active) return false;
    if (status === "offboarded" && row.active) return false;
    if (!query) return true;
    return [row.name, roleLabels[row.role], row.branch ?? "", row.team ?? "", row.extension ?? ""]
      .some((value) => value.toLowerCase().includes(query));
  });

  const hasFilters = Boolean(query || activeBranch || activeTeam || status !== "all");
  const total = directory?.meta.total ?? 0;
  const currentPage = directory?.meta.page ?? 1;
  const perPage = directory?.meta.per_page ?? 25;
  const start = total ? (currentPage - 1) * perPage + 1 : 0;
  const end = Math.min(total, currentPage * perPage);

  return (
    <section ref={ref} id="directory" aria-labelledby="directory-title" className={styles.directoryCard}>
      <header className={styles.directoryHead}>
        <div>
          <h3 id="directory-title">
            Member directory
            <span className={styles.count}>{total}</span>
          </h3>
          <p>Search members across your visible scope by branch, team, role, or extension.</p>
        </div>
        <div className={styles.introActions}>
          {hasFilters && (
            <button
              type="button"
              className={styles.quietButton}
              onClick={() => { setSearch(""); setBranch(""); setTeam(""); setStatus("all"); }}
            >
              Reset filters
            </button>
          )}
          {onInviteMember && (
            <button type="button" className={styles.addButton} onClick={onInviteMember}>
              <UserPlus size={16} aria-hidden="true" />
              Add member
            </button>
          )}
        </div>
      </header>

      <div className={styles.directoryFilters}>
        <label className={styles.filterField} htmlFor={searchId}>
          <span>Search</span>
          <span className={styles.searchWrap}>
            <Search size={15} className={styles.searchIcon} aria-hidden="true" />
            <input
              id={searchId}
              type="search"
              value={search}
              onChange={(event) => setSearch(event.target.value)}
              placeholder="Name, role, extension…"
            />
          </span>
        </label>

        <label className={styles.filterField} htmlFor={branchId}>
          <span>Branch</span>
          <select id={branchId} value={activeBranch} onChange={(event) => { setBranch(event.target.value); setTeam(""); }}>
            <option value="">All branches</option>
            {availableBranches.map((item) => <option key={item} value={item}>{item}</option>)}
          </select>
        </label>

        <label className={styles.filterField} htmlFor={teamId}>
          <span>Team</span>
          <select id={teamId} value={activeTeam} onChange={(event) => setTeam(event.target.value)}>
            <option value="">All teams</option>
            {availableTeams.map((item) => <option key={item} value={item}>{item}</option>)}
          </select>
        </label>

        <div className={styles.filterField}>
          <span>Status</span>
          <div className={styles.statusSegments} role="group" aria-label="Filter members by status">
            {(["all", "active", "offboarded"] as const).map((option) => (
              <button
                key={option}
                type="button"
                aria-pressed={status === option}
                onClick={() => setStatus(option)}
              >
                {option === "all" ? "All" : option === "active" ? "Active" : "Offboarded"}
              </button>
            ))}
          </div>
        </div>
      </div>

      {filteredRows.length > 0 ? (
        <div className={styles.tableWrap} role="region" tabIndex={0} aria-label="Workspace directory">
          <table className={styles.memberTable}>
            <caption className="visually-hidden">Workspace directory</caption>
            <thead>
              <tr>
                <th scope="col">Name</th>
                <th scope="col">Role</th>
                <th scope="col">Branch</th>
                <th scope="col">Team</th>
                <th scope="col">Extension</th>
                <th scope="col">Status</th>
                {canManageMembers && onManageMember && <th scope="col">Actions</th>}
              </tr>
            </thead>
            <tbody>
              {filteredRows.map((row) => (
                <tr key={row.employee_id}>
                  <th scope="row">
                    <div className={styles.memberIdentity}>
                      <span className={styles.memberAvatar} aria-hidden="true">{initialsOf(row.name)}</span>
                      <span>{row.name}</span>
                    </div>
                  </th>
                  <td><span className={styles.roleBadge}>{roleLabels[row.role]}</span></td>
                  <td>{row.branch ?? "—"}</td>
                  <td>{row.team ?? "—"}</td>
                  <td>{row.extension ? <span className={styles.extBadge}>{row.extension}</span> : "—"}</td>
                  <td>
                    <span className={styles.statusPill} data-active={row.active}>
                      <span className={styles.statusDot} aria-hidden="true" />
                      {row.active ? "Active" : "Offboarded"}
                    </span>
                  </td>
                  {canManageMembers && onManageMember && (
                    <td>
                      <button
                        type="button"
                        className={styles.cardLink}
                        aria-label={`Manage ${row.name}`}
                        onClick={() => onManageMember(row.employee_id)}
                      >
                        Manage
                      </button>
                    </td>
                  )}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      ) : (
        <p className={styles.empty}>
          {directory === null
            ? "Loading directory…"
            : hasFilters
              ? "No members on this page match the current filters."
              : "No members are visible in your workspace yet."}
        </p>
      )}

      {directory && (
        <div className={styles.directoryFooter}>
          <p className={styles.directoryMeta}>
            {total ? `Showing ${start}–${end} of ${total} members` : "0 members"}
            {hasFilters && rows.length > 0 ? ` (${filteredRows.length} matching filters on this page)` : ""}
          </p>
          {(directory.meta.page > 1 || directory.meta.total > directory.meta.per_page) && (
            <nav className={styles.pager} aria-label="Directory pages">
              <button type="button" disabled={pending || directory.meta.page <= 1} onClick={() => void onPage(directory.meta.page - 1)}>
                Previous
              </button>
              <span>Page {directory.meta.page}</span>
              <button
                type="button"
                disabled={pending || directory.meta.page * directory.meta.per_page >= directory.meta.total}
                onClick={() => void onPage(directory.meta.page + 1)}
              >
                Next
              </button>
            </nav>
          )}
        </div>
      )}
    </section>
  );
}

function initialsOf(name: string) {
  return name.trim().split(/\s+/).slice(0, 2).map((part) => part.charAt(0).toUpperCase()).join("") || "?";
}

const hint: Record<StructureKind, string> = {
  branches: "Each branch is a location or a business unit with its own leader and capacity.",
  departments: "Departments group related teams inside one branch.",
  teams: "Teams are the smallest group. People are invited into a team.",
};

function ItemCard({
  kind,
  row,
  structure,
  manager,
  canInvite,
  canReadDirectory,
  busy,
  open,
  onViewMembers,
  onInviteToTeam,
}: {
  kind: StructureKind;
  row: StructureItem;
  structure: Structure;
  manager: boolean;
  canInvite: boolean;
  canReadDirectory: boolean;
  busy: boolean;
  open: (next: Editor) => void;
  onViewMembers: (branchName: string, teamName?: string) => void;
  onInviteToTeam: (branchId: string, teamId?: string) => void;
}) {
  const branch = structure.branches.find(({ id }) => id === row.branch_id);
  const department = structure.departments.find(({ id }) => id === row.department_id);
  const capacity = row.member_capacity ?? null;
  const members = row.member_count ?? 0;
  const percent = capacity ? Math.min(100, Math.round(100 * members / capacity)) : 0;

  return (
    <li className={styles.card} data-kind={kind}>
      <div className={styles.cardTop}>
        <div className={styles.cardTitle}>
          <span className={styles.cardIcon} aria-hidden="true">
            {kind === "branches" ? <Building2 size={17} /> : kind === "departments" ? <Layers3 size={17} /> : <Users size={17} />}
          </span>
          <h4>{row.name}</h4>
        </div>
        {manager && (
          <div className={styles.cardActions}>
            <button type="button" disabled={busy} aria-label={"Edit " + row.name} onClick={() => open({ kind, item: row })}>
              Edit
            </button>
            <button
              type="button"
              className={styles.remove}
              disabled={busy}
              aria-label={"Remove " + row.name}
              onClick={() => open({ kind, item: row, remove: true })}
            >
              Remove
            </button>
          </div>
        )}
      </div>
      {row.description && <p className={styles.description}>{row.description}</p>}
      <ul className={styles.facts}>
        {branch && kind !== "branches" && <li><span className={styles.tag}>Branch</span>{branch.name}</li>}
        {department && kind === "teams" && <li><span className={styles.tag}>Department</span>{department.name}</li>}
        {row.location && <li><MapPin size={14} aria-hidden="true" />{row.location}</li>}
        {row.leader_email && <li><Mail size={14} aria-hidden="true" /><a href={`mailto:${row.leader_email}`}>{row.leader_email}</a></li>}
        <li>
          <Users size={14} aria-hidden="true" />
          {members === 1 ? "1 member" : `${members} members`}
          {capacity ? <span className={styles.capacityNote}>of {capacity}</span> : null}
        </li>
        {kind === "branches" && <li><Layers3 size={14} aria-hidden="true" />{row.department_count ?? 0} departments · {row.team_count ?? 0} teams</li>}
        {kind === "departments" && <li><Users size={14} aria-hidden="true" />{row.team_count ?? 0} teams</li>}
      </ul>
      {capacity ? <div className={styles.meter} role="presentation"><span style={{ width: `${percent}%` }} /></div> : null}
      {(canReadDirectory || (kind === "teams" && canInvite)) && kind !== "departments" && (
        <div className={styles.cardFooter}>
          {canReadDirectory && (
            <button
              type="button"
              className={styles.cardLink}
              aria-label={`View members in ${row.name}`}
              onClick={() => onViewMembers(kind === "branches" ? row.name : (branch?.name ?? ""), kind === "teams" ? row.name : "")}
            >
              <Users size={13} aria-hidden="true" />
              View members
            </button>
          )}
          {kind === "teams" && canInvite && row.branch_id && (
            <button
              type="button"
              className={styles.cardLink}
              aria-label={`Invite member to ${row.name}`}
              onClick={() => onInviteToTeam(row.branch_id!, row.id)}
            >
              <UserPlus size={13} aria-hidden="true" />
              Invite to team
            </button>
          )}
        </div>
      )}
    </li>
  );
}

function StructureDialog({
  editor,
  structure,
  defaultBranchId,
  submit,
  busy,
  close,
}: {
  editor: Editor;
  structure: Structure;
  defaultBranchId: string;
  submit: (event: FormEvent<HTMLFormElement>) => Promise<void>;
  busy: boolean;
  close: () => void;
}) {
  const { item, kind, remove } = editor;
  const title = useId();
  const nameRef = useRef<HTMLInputElement>(null);
  const [branch, setBranch] = useState(item?.branch_id ?? (defaultBranchId || structure.branches[0]?.id || ""));
  const noun = kind === "organization" ? "organization" : singular[kind];
  const heading = remove ? `Remove ${item?.name}` : `${item ? "Edit" : "Add"} ${noun}`;

  useEffect(() => {
    const escape = (event: KeyboardEvent) => { if (event.key === "Escape") close(); };
    document.addEventListener("keydown", escape);
    if (!remove) nameRef.current?.focus();
    return () => document.removeEventListener("keydown", escape);
  }, [close, remove]);

  return (
    <div className={styles.overlay} onMouseDown={(event) => { if (event.target === event.currentTarget) close(); }}>
      <div className={styles.dialog} role="dialog" aria-modal="true" aria-labelledby={title}>
        <header className={styles.dialogHead}>
          <div>
            <p className={styles.eyebrow}>{remove ? "Confirm change" : kind === "organization" ? "Organization settings" : `${plural[kind]} · setup`}</p>
            <h3 id={title}>{heading}</h3>
            <p>{remove ? "This cannot be undone. Items with linked people or teams cannot be removed." : detailHint[kind]}</p>
          </div>
          <button type="button" className={styles.close} aria-label="Close dialog" onClick={close}><X size={18} /></button>
        </header>
        <form className={styles.form} onSubmit={submit}>
          <fieldset className={styles.fields} disabled={busy}>
            {remove ? (
              <p className={styles.warning}>You are about to remove <strong>{item?.name}</strong>.</p>
            ) : (
              <>
                <label className={styles.wide}>Name
                  <input ref={nameRef} name="name" maxLength={150} required defaultValue={item?.name} placeholder={placeholder[kind]} />
                </label>
                {kind === "organization" && (
                  <label className={styles.wide}>Business time zone
                    <input name="timezone" required defaultValue={structure.organization.timezone} placeholder="Asia/Kolkata" />
                    <small>Use an IANA name, for example Asia/Kolkata.</small>
                  </label>
                )}
                <label className={styles.wide}>Description
                  <textarea
                    name="description"
                    maxLength={500}
                    rows={3}
                    defaultValue={item?.description ?? ""}
                    placeholder={describe[kind]}
                  />
                  <small>Shown on the card. Keep it short.</small>
                </label>
                {(kind === "departments" || kind === "teams") && !item && (
                  <label>Parent branch
                    <select name="branch" required value={branch} onChange={(event) => setBranch(event.target.value)}>
                      {structure.branches.map((row) => <option key={row.id} value={row.id}>{row.name}</option>)}
                    </select>
                  </label>
                )}
                {kind === "teams" && (
                  <label>Department
                    <select key={branch} name="department" defaultValue={item?.department_id ?? ""}>
                      <option value="">No department</option>
                      {structure.departments.filter((row) => row.branch_id === branch).map((row) => <option key={row.id} value={row.id}>{row.name}</option>)}
                    </select>
                  </label>
                )}
                {kind === "branches" && (
                  <label>Location
                    <input name="location" maxLength={150} defaultValue={item?.location ?? ""} placeholder="Chennai, India" />
                  </label>
                )}
                {kind !== "organization" && (
                  <label>Leader email
                    <input name="leader_email" type="email" maxLength={254} defaultValue={item?.leader_email ?? ""} placeholder="lead@company.com" />
                    <small>Used to contact the person who runs this {noun}.</small>
                  </label>
                )}
                {(kind === "branches" || kind === "teams") && (
                  <label>Planned members
                    <input name="member_capacity" type="number" min={0} max={10000} defaultValue={item?.member_capacity ?? ""} placeholder="25" />
                    <small>Optional. Shows how full this {noun} is.</small>
                  </label>
                )}
              </>
            )}
            <label className={styles.wide}>{remove ? "Reason for removal" : "Reason for this change"}
              <input name="reason" required maxLength={500} placeholder="Why are you making this change?" />
              <small>Saved in the audit log.</small>
            </label>
            <div className={styles.dialogActions}>
              <button type="button" onClick={close}>Cancel</button>
              <button className={styles.primaryButton}>{remove ? "Confirm removal" : "Save " + noun}</button>
            </div>
          </fieldset>
        </form>
      </div>
    </div>
  );
}

const placeholder: Record<StructureKind | "organization", string> = {
  organization: "Sam Enterprises",
  branches: "Chennai branch",
  departments: "Customer care",
  teams: "Inbound team",
};

const describe: Record<StructureKind | "organization", string> = {
  organization: "What does your business do?",
  branches: "What does this branch handle? Who does it serve?",
  departments: "Which teams sit here and what do they do?",
  teams: "What work does this team do each day?",
};

const detailHint: Record<StructureKind | "organization", string> = {
  organization: "Change your business name or time zone. The time zone sets how dates and hours appear.",
  branches: "Name the branch, say where it is, and name the person who leads it.",
  departments: "Group related teams in one branch so work is easy to find.",
  teams: "A team belongs to one branch. Add a department if the team fits inside one.",
};
