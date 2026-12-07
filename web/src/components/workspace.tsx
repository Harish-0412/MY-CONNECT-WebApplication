"use client";

import { useEffect, useState } from "react";
import { api, ApiError, type DirectoryMember, type DirectoryPage, type EmployeeSession, type Role } from "../lib/api";
import { branchName, defaultEmployee, fixtureEmployees, organization, previewDirectory, roleLabels, teamName } from "../lib/fixture";
import DataTable, { type Column } from "./data-table";
import FormField from "./form-field";

const columns: Column<DirectoryMember>[] = [
  { key: "name", label: "Name", cell: (member) => member.name },
  { key: "role", label: "Role", cell: (member) => roleLabels[member.role] },
  { key: "branch", label: "Branch", cell: (member) => member.branch ?? "—" },
  { key: "team", label: "Team", cell: (member) => member.team ?? "—" },
  { key: "extension", label: "Extension", cell: (member) => member.extension ?? "—" },
  { key: "status", label: "Status", cell: (member) => (
    <span className={member.active ? "status active" : "status inactive"}>{member.active ? "Active" : "Offboarded"}</span>
  ) },
];

const roleContent: Record<Role, { title: string; scope: string; directory: string }> = {
  super_admin: { title: "Organization workspace", scope: "Organization", directory: "People across the organization" },
  branch_admin: { title: "Branch workspace", scope: "Branch", directory: "People in your branch" },
  team_leader: { title: "Team workspace", scope: "Team", directory: "People in your team" },
  employee: { title: "My workspace", scope: "Own work", directory: "Your directory profile" },
};

export default function Workspace() {
  const [selected, setSelected] = useState(defaultEmployee);
  const [previewId, setPreviewId] = useState(defaultEmployee);
  const [session, setSession] = useState<EmployeeSession | null>(null);
  const [directory, setDirectory] = useState<DirectoryPage | null>(null);
  const [demoEnabled, setDemoEnabled] = useState(false);
  const [pending, setPending] = useState(true);
  const [error, setError] = useState("");

  useEffect(() => {
    let active = true;
    async function restore() {
      try {
        const capabilities = await api.capabilities();
        if (active) setDemoEnabled(capabilities.demo_sessions);
        const employee = await api.me();
        const page = employee.permissions.includes("directory.read") ? await api.directory() : null;
        if (active) {
          setSession(employee);
          setDirectory(page);
          if (fixtureEmployees.some((member) => member.id === employee.employee_id && member.active)) {
            setSelected(employee.employee_id);
          }
        }
      } catch (cause) {
        if (active && !(cause instanceof ApiError && cause.status === 401)) {
          setError("The session could not be restored. Fixture previews are available.");
        }
      } finally {
        if (active) setPending(false);
      }
    }
    void restore();
    return () => { active = false; };
  }, []);

  function displayError(cause: unknown) {
    if (cause instanceof ApiError && (cause.status === 401 || cause.status === 403)) {
      setSession(null);
      setDirectory(null);
    }
    setError(cause instanceof Error ? cause.message : "The request could not be completed.");
  }

  async function switchView(authenticated: boolean) {
    setError("");
    if (!authenticated && !session) {
      setPreviewId(selected);
      return;
    }
    setPending(true);
    try {
      if (authenticated) {
        await api.openDemoSession({ employee_id: selected });
        setSession(null);
        setDirectory(null);
        const employee = await api.me();
        const page = employee.permissions.includes("directory.read") ? await api.directory() : null;
        setSession(employee);
        setDirectory(page);
      } else {
        await api.signOut();
        setSession(null);
        setDirectory(null);
        setPreviewId(selected);
      }
    } catch (cause) {
      displayError(cause);
    } finally {
      setPending(false);
    }
  }

  async function goToPage(page: number) {
    setPending(true);
    setError("");
    try {
      setDirectory(await api.directory(page));
    } catch (cause) {
      displayError(cause);
    } finally {
      setPending(false);
    }
  }

  const previewEmployee = fixtureEmployees.find((member) => member.id === previewId)!;
  const employee = session ?? { name: previewEmployee.name, role: previewEmployee.role };
  const labels = roleContent[employee.role];
  const page = session ? directory : previewDirectory(previewId);
  const locations = session
    ? [session.scope.branch_name, session.scope.team_name]
    : [branchName(previewEmployee.branch_id), teamName(previewEmployee.team_id)];
  const details = locations.filter(Boolean).join(" · ") || (session?.scope.organization_name ?? organization.name);
  const canViewDirectory = !session || session.permissions.includes("directory.read");
  const mode = session ? "API session" : "Fixture preview";

  return (
    <>
      <a className="skip-link" href="#workspace">Skip to workspace</a>
      <header className="topbar">
        <a className="brand" href="#workspace">
          <span className="brand-mark" aria-hidden="true"><i /><i /><i /></span>
          MY CONNECT
        </a>
        <span className={"mode" + (session ? " connected" : "")} role="status"><i aria-hidden="true" />{mode}</span>
      </header>
      <div className="shell">
        <aside className="sidebar">
          <nav aria-label="Workspace">
            <a href="#workspace">Overview</a>
            {canViewDirectory && <a href="#directory">Directory</a>}
          </nav>
          <section className="sidebar-profile" aria-label="Current employee">
            <span className="avatar" aria-hidden="true">{employee.name.split(" ").map((part) => part[0]).slice(0, 2).join("")}</span>
            <div><strong>{employee.name}</strong><span>{roleLabels[employee.role]}</span></div>
          </section>
        </aside>
        <main id="workspace" tabIndex={-1} className="main">
          <section className="overview" aria-labelledby="workspace-title">
            <div>
              <p className="eyebrow">{roleLabels[employee.role]}</p>
              <h1 id="workspace-title">{labels.title}</h1>
              <p className="workspace-scope">{details}</p>
            </div>
            <dl className="scope-card">
              <div><dt>Access scope</dt><dd>{labels.scope}</dd></div>
              <div><dt>Visible people</dt><dd>{page?.meta.total ?? "—"}</dd></div>
            </dl>
          </section>

          <form className="switcher" aria-label="Workspace view" onSubmit={(event) => { event.preventDefault(); void switchView(false); }}>
            <FormField id="employee" label="Demo identity">
              <select id="employee" value={selected} disabled={pending} onChange={(event) => setSelected(event.target.value)}>
                {fixtureEmployees.filter((member) => member.active).map((member) => (
                  <option key={member.id} value={member.id}>{roleLabels[member.role]} · {member.name}</option>
                ))}
              </select>
            </FormField>
            <div className="form-actions">
              <button type="submit" disabled={pending}>{session ? "Sign out to preview" : "Preview"}</button>
              {demoEnabled && <button className="primary" type="button" disabled={pending} onClick={() => void switchView(true)}>Use API session</button>}
            </div>
          </form>
          {error && <p className="error" role="alert">{error}</p>}
          {canViewDirectory && <section id="directory" aria-labelledby="directory-title" className="directory" aria-busy={pending}>
            <header><h2 id="directory-title">Directory</h2><p>{labels.directory}</p></header>
            <DataTable caption="Workspace directory" columns={columns} rows={page?.data ?? []} rowKey={(member) => member.employee_id} />
            {session && page && (page.meta.page > 1 || page.meta.total > page.meta.per_page) && (
              <nav className="pagination" aria-label="Directory pages">
                <button disabled={pending || page.meta.page <= 1} onClick={() => void goToPage(page.meta.page - 1)}>Previous</button>
                <span>Page {page.meta.page}</span>
                <button disabled={pending || page.meta.page * page.meta.per_page >= page.meta.total} onClick={() => void goToPage(page.meta.page + 1)}>Next</button>
              </nav>
            )}
          </section>}
        </main>
      </div>
    </>
  );
}
