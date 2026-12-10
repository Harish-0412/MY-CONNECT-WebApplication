"use client";

import type { EmployeeSession } from "../lib/api";
import Notifications from "./notifications";
import Schedules from "./schedules";

export default function Communications({ section, permissions, onSessionExpired }: {
  section: string;
  permissions: EmployeeSession["permissions"];
  onSessionExpired: () => void;
}) {
  const canReadInbox = permissions.includes("notification.read");
  const canReadSchedules = permissions.includes("schedule.read");
  const scheduleView = canReadSchedules && (!canReadInbox || section === "schedules" || section === "communications/schedules");

  return <div className="communications-workspace">
    <div className="communications-intro">
      <p>See what needs attention, review delivery, and plan reminders in one place.</p>
      <nav className="communications-tabs" aria-label="Communications views">
        {canReadInbox && <a href="#communications/inbox" aria-current={!scheduleView ? "page" : undefined}>Inbox</a>}
        {canReadSchedules && <a href="#communications/schedules" aria-current={scheduleView ? "page" : undefined}>Schedules</a>}
      </nav>
    </div>
    {scheduleView
      ? <Schedules onSessionExpired={onSessionExpired} canManage={permissions.includes("schedule.manage")} />
      : canReadInbox
        ? <Notifications onSessionExpired={onSessionExpired} />
        : <Schedules onSessionExpired={onSessionExpired} canManage={permissions.includes("schedule.manage")} />}
  </div>;
}
