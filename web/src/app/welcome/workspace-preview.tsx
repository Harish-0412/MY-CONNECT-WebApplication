"use client";

import { useState, type PointerEvent } from "react";
import type { Role } from "../../lib/api";
import { roleLabels, workspaceTitles } from "../../lib/workspace-labels";
import styles from "./welcome.module.css";

const scopes: Record<Role, string> = {
  super_admin: "All branches and teams",
  branch_admin: "Teams in your branch",
  team_leader: "People on your team",
  employee: "Your own profile",
};

const levels: Role[] = ["super_admin", "branch_admin", "team_leader", "employee"];

function moveLight(event: PointerEvent<HTMLElement>) {
  if (event.pointerType !== "mouse" || !window.matchMedia("(hover: hover) and (prefers-reduced-motion: no-preference)").matches) return;
  const panel = event.currentTarget;
  const bounds = panel.getBoundingClientRect();
  panel.style.setProperty("--light-x", `${event.clientX - bounds.left}px`);
  panel.style.setProperty("--light-y", `${event.clientY - bounds.top}px`);
}

export default function WorkspacePreview() {
  const [role, setRole] = useState<Role>("branch_admin");
  return (
    <section className={styles.preview} onPointerMove={moveLight} aria-labelledby="preview-heading">
      <div className={styles.previewHead}><h2 id="preview-heading">Workspace preview</h2><span aria-hidden="true">◉</span></div>
      <div className={styles.scopeMap} aria-hidden="true">
        <div className={styles.globe}>{Array.from({ length: 22 }, (_, n) => <b key={n} style={{ transform: `rotateY(${n * 8.18}deg)` }} />)}</div>
        {levels.map((level, index) => (
          <div key={level} className={styles.orbit} data-selected={level === role} style={{ width: `${94 - index * 22}%`, height: `${91 - index * 22}%` }}>
            <i />
          </div>
        ))}
      </div>
      <div className={styles.readout} aria-live="polite"><h3>{workspaceTitles[role]}</h3><p>{scopes[role]}</p></div>
      <div className={styles.roles} role="group" aria-label="Preview a role">
        {levels.map((level) => <button key={level} type="button" aria-pressed={level === role} onClick={() => setRole(level)}>{roleLabels[level]}</button>)}
      </div>
    </section>
  );
}

