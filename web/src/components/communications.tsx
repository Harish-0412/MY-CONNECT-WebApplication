"use client";

import type { EmployeeSession } from "../lib/api";
import Notifications from "./notifications";
import Schedules from "./schedules";
import Workflows from "./workflows";
import DeliveryOperations from "./delivery-operations";
import styles from "./communications.module.css";

export default function Communications({ section, session, inboxSignal = 0, onUnreadChanged, onSessionExpired }: {
  section: string;
  session: EmployeeSession;
  inboxSignal?: number;
  onUnreadChanged?: () => void;
  onSessionExpired: () => void;
}) {
  const permissions = session.permissions;
  const canReadInbox = permissions.includes("notification.read");
  const canReadSchedules = permissions.includes("schedule.read");
  const workView = section === "communications/work";
  const operationsView = section === "communications/operations" && permissions.includes("workflow.override");
  const scheduleView = canReadSchedules && (!canReadInbox || section === "schedules" || section === "communications/schedules");

  return <div className={styles.workspace}>
    <div className={styles.intro} data-tour="communications-tabs">
      <div><span className={styles.kicker}>TEAM OPERATIONS</span><h2>Communications &amp; work</h2><p>Message colleagues across branches, receive push alerts, and keep every follow-up moving.</p></div>
      <nav className={styles.tabs} aria-label="Communications views">
        <a href="#communications/work" aria-current={workView ? "page" : undefined}>Work queue</a>
        {canReadInbox && <a href="#communications/inbox" aria-current={!workView && !scheduleView && !operationsView ? "page" : undefined}>Inbox &amp; messages</a>}
        {canReadSchedules && <a href="#communications/schedules" aria-current={scheduleView ? "page" : undefined}>Schedules</a>}
        {permissions.includes("workflow.override") && <a href="#communications/operations" aria-current={operationsView ? "page" : undefined}>Delivery operations</a>}
      </nav>
    </div>
    <div data-tour="communications-content">{workView ? <Workflows session={session} onSessionExpired={onSessionExpired} /> : operationsView
      ? <DeliveryOperations onSessionExpired={onSessionExpired} canRunProof={permissions.includes("governance.manage")} /> : scheduleView
      ? <Schedules onSessionExpired={onSessionExpired} canManage={permissions.includes("schedule.manage")} />
      : canReadInbox
        ? <Notifications session={session} inboxSignal={inboxSignal} onUnreadChanged={onUnreadChanged} onSessionExpired={onSessionExpired} />
        : <Schedules onSessionExpired={onSessionExpired} canManage={permissions.includes("schedule.manage")} />}</div>
  </div>;
}
