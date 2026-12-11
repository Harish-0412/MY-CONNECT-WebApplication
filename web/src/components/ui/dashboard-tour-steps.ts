import {
  Activity, BarChart3, Bell, BookOpen, Building2, CalendarClock, CheckCircle2,
  ClipboardList, Compass, Contact, FileUp, LayoutGrid, ListChecks, Lock,
  PhoneCall, Settings2, ShieldCheck, Sparkles, Users, type LucideIcon,
} from "lucide-react";
import type { EmployeeSession } from "../../lib/api";
import { roleHomeHash, roleLabels } from "../../lib/workspace-labels";

export type DashboardTourStep = {
  id: string;
  chapter: string;
  href: string;
  target: string;
  heading: string;
  description: string;
  icon: LucideIcon;
};

export function dashboardTourSteps(session: EmployeeSession): DashboardTourStep[] {
  const permissions = new Set(session.permissions);
  const home = `/#${roleHomeHash[session.role]}`;
  const role = session.role;
  const scope = role === "super_admin" ? "your organization"
    : role === "branch_admin" ? "your branch"
      : role === "team_leader" ? "your team" : "your assigned work";
  const steps: DashboardTourStep[] = [];
  const add = (step: DashboardTourStep, permission?: string) => {
    if (!permission || permissions.has(permission as EmployeeSession["permissions"][number])) steps.push(step);
  };

  add({ id: "welcome", chapter: "Your workspace", href: home, target: '[data-tour="page-heading"]',
    heading: `Welcome to your ${roleLabels[role]} workspace`,
    description: `This is your starting point after sign-in. Every figure, list and action is limited to ${scope}. This tour opens the pages available to your role and shows where to continue your work.`, icon: Sparkles });
  const navDescription = role === "employee"
    ? "Use My leads, My callbacks, Recent calls and Inbox at the top to jump straight to your assigned work. More opens Calling workspace, My profile and Schedules."
    : role === "team_leader"
      ? "Use Team queue, Team calls and Team leads at the top to manage your team's backlog and calls. More opens Team callbacks, Team structure and Inbox."
      : role === "branch_admin"
        ? "Use Staff, Assignments and Branch reports at the top to manage your branch team and queues. More opens Calling workspace, Branch leads, Imports, Privacy and CRM settings."
        : "Use Branches, Governance, Audit and Organization reporting at the top. More opens Calling workspace, Staff, Assignments, Customer directory, Imports, Privacy, CRM settings and Readiness.";
  add({ id: "navigation", chapter: "Your workspace", href: home, target: '[data-tour="dashboard-nav"]',
    heading: "Move between your services", description: navDescription, icon: Compass });
  add({ id: "hero", chapter: "Your workspace", href: home, target: '[data-tour="work-hero"]',
    heading: role === "employee" ? "My work today" : role === "team_leader" ? "Your team at a glance" : role === "branch_admin" ? "Your branch at a glance" : "The organization at a glance",
    description: role === "employee" ? "Start here to see your assigned enquiries and follow-ups. A new assignment appears in your own queue without choosing a role or searching another team's work."
      : `This overview shows the work waiting across ${scope}, including enquiries, callbacks and calls that need attention.`, icon: LayoutGrid });
  add({ id: "metrics", chapter: "Your workspace", href: home, target: '[data-tour="work-metrics"]',
    heading: "Live work counts", description: "These cards count open enquiries, work due today, overdue callbacks and calls needing an outcome. Leaders and admins also see unassigned work and live calls in their scope. Select a card to open the relevant page.", icon: BarChart3 });
  add({ id: "callbacks", chapter: "Your workspace", href: home, target: '[data-tour="work-tasks"]',
    heading: "Callbacks and follow-ups", description: "The priority list links straight to each callback. Open one to review its due time and customer context, place the call, and finish the follow-up.", icon: CalendarClock }, "telephony.read");
  add({ id: "enquiries", chapter: "Your workspace", href: home, target: '[data-tour="work-leads"]',
    heading: role === "employee" ? "Your assigned enquiries" : "Enquiries in your scope",
    description: "Open a listed enquiry to see its customer, owner, notes, assignment history and timeline. Each link lands on that specific record.", icon: Contact }, "crm.read");
  add({ id: "outcomes", chapter: "Your workspace", href: home, target: '[data-tour="work-outcomes"]',
    heading: "Recent call outcomes", description: "Review finished calls and their recorded outcomes here. The call link opens the individual call record; calls still awaiting an outcome are counted above.", icon: CheckCircle2 }, "telephony.read");
  if (role === "super_admin") {
    add({ id: "analytics", chapter: "Your workspace", href: home, target: '[data-tour="dashboard-toolbar"]',
      heading: "Explore activity and workforce", description: "Switch between Overview, Enquiry activity and Workforce. The charts show recent enquiry volume, account activation and roles across the organization; the time zone sets the business context for dates.", icon: BarChart3 });
  }
  add({ id: "account", chapter: "Your workspace", href: home, target: '[data-tour="account-tools"]',
    heading: "Your account and calling status", description: "Your name and role stay visible here. Use availability to signal when you can take calls, Inbox for alerts and messages, Tour to revisit this guide, and Sign out when finished.", icon: Users });

  add({ id: "structure", chapter: "Organization", href: "/organization", target: "#organization",
    heading: role === "team_leader" ? "See your team structure" : "Manage your organization structure",
    description: role === "team_leader" ? "Review the branch, departments and team visible to you. Your leader access does not let you change another team's membership."
      : "Review branches, departments and teams. Authorized admins can add or edit structure, inspect capacity and open the people in each scope.", icon: Building2 }, "structure.read");
  add({ id: "directory", chapter: "Organization", href: "/organization#directory", target: "#directory",
    heading: "Find the right colleague", description: "The member directory shows people in your permitted scope. Filter by name, branch, team or status; managers can open a profile for permitted changes.", icon: Users }, "directory.read");
  add({ id: "workforce", chapter: "Organization", href: "/organization#workforce", target: "#workforce",
    heading: "Invite and manage employees", description: "Invite staff with their role, branch and team already assigned. They set their own password during activation. Here you can review status, update access with a reason, grant manual dialing explicitly and offboard when needed.", icon: ShieldCheck }, "workforce.manage");
  add({ id: "bulk-setup", chapter: "Organization", href: "/organization#bulk-setup", target: "#bulk-setup",
    heading: "Set up many teams and people", description: "Preview a bulk spreadsheet of branches, teams and workers before committing it. Review row errors first; accepted entries keep the same role and scope rules as individual invitations.", icon: FileUp }, "organization.manage");

  add({ id: "calling", chapter: "Calling", href: "/#telephony", target: "#telephony-title",
    heading: "Your calling workspace", description: "See availability, call activity and your personal call endpoint. Lead calls stay within your assigned scope. Active calls, callback tasks, dispositions and recent sessions share this workspace.", icon: PhoneCall }, "telephony.read");
  add({ id: "place-call", chapter: "Calling", href: "/#telephony", target: "#start-call-title",
    heading: "Start a customer call", description: permissions.has("telephony.manual_dial")
      ? "Enter an accessible lead ID for a CRM call, or switch to Phone number for the manual dialing grant on your account. Your organization's dialing settings still apply."
      : "Enter an accessible lead ID to call its customer. Calling an arbitrary phone number requires a separate grant from an administrator.", icon: PhoneCall }, "telephony.call");
  add({ id: "live-call", chapter: "Calling", href: "/#telephony", target: '[aria-label="Live call monitor"]',
    heading: "Follow the live connection", description: "Watch the active call, its connection legs and status. When it ends, record the outcome and any next action before starting another outbound call.", icon: Activity }, "telephony.read");
  add({ id: "call-tasks", chapter: "Calling", href: "/#telephony", target: "#tasks-queue-title",
    heading: "Work the callback queue", description: "Filter callbacks and follow-ups by status, then open the exact task. Due and overdue work on your dashboard points back here.", icon: ClipboardList }, "telephony.read");
  add({ id: "dispositions", chapter: "Calling", href: "/#telephony", target: "#dispositions-queue-title",
    heading: "Finish every call record", description: permissions.has("telephony.dispositions.resolve")
      ? "Record the outcome after a call. Your role can also review and resolve supervisor dispositions visible in your scope."
      : "Record the outcome after each call. Items awaiting an outcome stay in the pending queue until they are completed or reviewed by a supervisor.", icon: CheckCircle2 }, "telephony.read");
  add({ id: "call-history", chapter: "Calling", href: "/#telephony", target: "#recent-calls-title",
    heading: "Review recent calls", description: "Filter the call list by state, open a session, and check its call path, duration and final outcome. This history follows the same role scope as your dashboard.", icon: Activity }, "telephony.read");
  add({ id: "central-telephony", chapter: "Calling", href: "/#telephony", target: "#central-settings-title",
    heading: "Set calling policy and capacity", description: "Super Admins configure the central numbers, provider connection, manual dialing policy, contact windows and traffic quotas here. Sensitive settings require a recorded reason.", icon: Settings2 }, "governance.manage");
  add({ id: "provider-inbox", chapter: "Calling", href: "/#telephony", target: "#inbox-title",
    heading: "Recover provider events", description: "Inspect webhook deliveries and reconciliation status. Reconcile stale call sessions when a provider event did not complete the local call record.", icon: ClipboardList }, "governance.manage");
  add({ id: "customers", chapter: "Calling", href: "/#customers", target: "#customers-title",
    heading: "Customer directory and enquiries", description: permissions.has("crm.intake")
      ? "Search customer contacts, open their enquiries and timelines, and create a new enquiry using the CRM catalog. Assignment and calling actions depend on your access."
      : "Search the customer contacts and enquiries assigned to your scope. Open a record to review its timeline and call that lead directly when permitted.", icon: Contact }, "crm.read");
  add({ id: "imports", chapter: "Calling", href: "/#imports", target: "#imports-title",
    heading: "Bring in customer data", description: "Upload a spreadsheet, preview accepted and rejected rows, then commit the accepted contacts and enquiries. Review recent import batches here.", icon: FileUp }, "crm.import");
  add({ id: "assignments", chapter: "Calling", href: "/#assignments", target: "#assignments-title",
    heading: "Distribute unassigned enquiries", description: role === "team_leader"
      ? "Assign eligible work only to your own team or use round robin within that team. The API also rejects cross-team requests sent directly."
      : "Choose an eligible owner or distribute work round robin. The pool is limited to your branch or organization scope, and selected teams must belong to the chosen branch.", icon: ListChecks }, "crm.assign");

  add({ id: "privacy", chapter: "Controls", href: "/#privacy", target: "#privacy-title",
    heading: "Handle privacy requests", description: "Track customer privacy cases and contact preferences in the permitted branches. Authorized managers can record, review and fulfil requests with an auditable status trail.", icon: Lock }, "privacy.read");
  add({ id: "catalog", chapter: "Controls", href: "/#catalog", target: "#catalog-title",
    heading: "Keep CRM choices current", description: "Manage the CRM catalog used during enquiry intake, including the choices and fields staff select when recording customer needs.", icon: Settings2 }, "crm.intake");

  add({ id: "communications", chapter: "Communications", href: "/#communications/inbox", target: '[data-tour="communications-tabs"]',
    heading: "Messages and work in one place", description: "Use these tabs for your work queue, messages and alerts, schedules, and any delivery operations available to your role. The inbox badge in the header shows unread items.", icon: Bell }, "notification.read");
  add({ id: "inbox", chapter: "Communications", href: "/#communications/inbox", target: '[data-tour="communications-content"]',
    heading: "Inbox and messages", description: "Read notifications and conversations with colleagues in your scope. Open an alert to reach the related work and keep the unread count current.", icon: Bell }, "notification.read");
  add({ id: "work-queue", chapter: "Communications", href: "/#communications/work", target: '[data-tour="communications-content"]',
    heading: "Follow the work queue", description: "Review workflow items and the next actions tied to customer work. Managers with override permission can intervene when an item needs escalation.", icon: ClipboardList }, "notification.read");
  add({ id: "schedules", chapter: "Communications", href: "/#communications/schedules", target: '[data-tour="communications-content"]',
    heading: "Plan follow-ups", description: permissions.has("schedule.manage")
      ? "View scheduled work and manage follow-up plans for your scope. Due work will also appear on the relevant dashboard and callback queue."
      : "View your scheduled work and upcoming follow-ups. Due items return to your dashboard and callback queue.", icon: CalendarClock }, "schedule.read");
  add({ id: "delivery", chapter: "Communications", href: "/#communications/operations", target: '[data-tour="communications-content"]',
    heading: "Resolve delivery issues", description: "Review delivery operations and retry or override workflow items when your managerial permission allows it.", icon: Activity }, "workflow.override");

  add({ id: "administrators", chapter: "Governance", href: "/#administrators", target: "#administrators-title",
    heading: "Manage administrators", description: "Review privileged accounts and administrator access across the organization. Governance actions are restricted to Super Admins.", icon: ShieldCheck }, "governance.manage");
  add({ id: "audit", chapter: "Governance", href: "/#audit", target: "#audit-title",
    heading: "Inspect privileged changes", description: "Use the audit trail to review sensitive role, scope, access and administrative changes with their recorded reasons.", icon: BookOpen }, "governance.audit.read");
  add({ id: "readiness", chapter: "Governance", href: "/#readiness", target: "#readiness-title",
    heading: "Check staging readiness", description: "Inspect live checks, required secret-store references and sign-offs before releasing operational changes.", icon: Activity }, "governance.manage");

  return steps;
}
