"use client";

import { useRef, useState, type KeyboardEvent } from "react";
import styles from "./engagement-plans.module.css";

const plans = [
  {
    id: "setup",
    tab: "Initial setup",
    title: "Bring your first branch online.",
    description: "Start with a branch, its teams, and the people who lead them. Invite employees once their team and role are ready.",
    cadence: "Once per branch",
    tasks: ["Set up branches and teams", "Assign administrators and team leaders", "Send account activation links"],
  },
  {
    id: "ongoing",
    tab: "Ongoing operations",
    title: "Keep your directory current.",
    description: "As people join, move, and leave, keep their team assignments and access in step with their work.",
    cadence: "Throughout the employee lifecycle",
    tasks: ["Invite new team members", "Update roles and team assignments", "Deactivate accounts when staff leave"],
  },
] as const;

export default function EngagementPlans() {
  const [selected, setSelected] = useState(0);
  const tabs = useRef<(HTMLButtonElement | null)[]>([]);

  function navigate(event: KeyboardEvent<HTMLButtonElement>, index: number) {
    let next: number;
    switch (event.key) {
      case "ArrowLeft":
      case "ArrowRight":
        next = 1 - index;
        break;
      case "Home":
        next = 0;
        break;
      case "End":
        next = plans.length - 1;
        break;
      default:
        return;
    }
    event.preventDefault();
    setSelected(next);
    tabs.current[next]?.focus();
  }

  return (
    <section id="plans" tabIndex={-1} className={styles.section} aria-labelledby="plans-title">
      <div className={styles.introduction}>
        <h2 id="plans-title">Plans and pricing.</h2>
        <p>Compare initial branch setup with ongoing workforce operations. Pricing details are pending.</p>
      </div>
      <div className={styles.selector} role="tablist" aria-label="Rollout stage" data-ongoing={selected === 1}>
        {plans.map((plan, index) => (
          <button
            key={plan.id}
            type="button"
            role="tab"
            id={`tab-${plan.id}`}
            aria-selected={selected === index}
            aria-controls={`panel-${plan.id}`}
            tabIndex={selected === index ? 0 : -1}
            ref={(element) => { tabs.current[index] = element; }}
            onClick={() => setSelected(index)}
            onKeyDown={(event) => navigate(event, index)}
          >
            {plan.tab}
          </button>
        ))}
      </div>
      <div className={styles.panels}>
        {plans.map((plan, index) => (
          <div
            key={plan.id}
            id={`panel-${plan.id}`}
            role="tabpanel"
            aria-labelledby={`tab-${plan.id}`}
            aria-hidden={selected !== index}
            inert={selected !== index}
            tabIndex={selected === index ? 0 : -1}
            className={styles.panel}
            data-active={selected === index}
            data-plan={plan.id}
          >
            <div className={styles.story}>
              <p className={styles.cadence}>{plan.cadence}</p>
              <h3>{plan.title}</h3>
              <p className={styles.description}>{plan.description}</p>
            </div>
            <ul className={styles.tasks}>
              {plan.tasks.map(task => <li key={task}>{task}</li>)}
            </ul>
          </div>
        ))}
      </div>
    </section>
  );
}
