"use client";

import { Check, ChevronDown } from "lucide-react";
import { useId, useState } from "react";
import styles from "./onboarding-tracker.module.css";

export type OnboardingStep = {
  id: string;
  title: string;
  description: string;
  done: boolean;
  href?: string;
  action?: string;
};

export default function OnboardingTracker({ steps, preferred }: { steps: OnboardingStep[]; preferred?: string }) {
  const id = useId();
  const completed = steps.filter((step) => step.done).length;
  const suggested = steps.find((step) => step.id === preferred && !step.done) ?? steps.find((step) => !step.done);
  const [expanded, setExpanded] = useState<string | null>();
  const openStep = expanded === undefined ? suggested?.id : expanded;

  return (
    <section className={styles.tracker} aria-labelledby={id + "-title"}>
      <header>
        <h2 id={id + "-title"}>Getting started</h2>
        <p>{completed} of {steps.length} steps completed</p>
      </header>
      <ol className={styles.steps}>
        {steps.map((step, index) => {
          const open = openStep === step.id;
          const panel = id + "-" + step.id;
          return (
            <li key={step.id} data-done={step.done}>
              <button type="button" aria-expanded={open} aria-controls={panel}
                onClick={() => setExpanded(open ? null : step.id)}>
                <span className={styles.marker} aria-hidden="true">{step.done ? <Check size={14} /> : index + 1}</span>
                <span>{step.title}{step.done && <span className={styles.sr}> (complete)</span>}</span>
                <ChevronDown size={15} className={styles.chevron} aria-hidden="true" />
              </button>
              <div id={panel} className={styles.content} hidden={!open}>
                <p>{step.description}</p>
                {!step.done && step.href && <a className={styles.action} href={step.href}>{step.action}</a>}
              </div>
            </li>
          );
        })}
      </ol>
    </section>
  );
}
