"use client";

import { Check, ChevronDown, X } from "lucide-react";
import { useId, useState } from "react";
import Link from "../app-link";
import styles from "./onboarding-tracker.module.css";

export type OnboardingStep = {
  id: string;
  title: string;
  description: string;
  done: boolean;
  href?: string;
  action?: string;
};

export default function OnboardingTracker({ steps, preferred, onClose }: { steps: OnboardingStep[]; preferred?: string; onClose?: () => void }) {
  const id = useId();
  const completed = steps.filter((step) => step.done).length;
  const suggested = steps.find((step) => step.id === preferred && !step.done) ?? steps.find((step) => !step.done);
  const [expanded, setExpanded] = useState<string | null>();
  const openStep = expanded === undefined ? suggested?.id : expanded;

  return (
    <section className={styles.tracker} aria-labelledby={id + "-title"}>
      <header>
        <div>
          <h2 id={id + "-title"}>Getting started</h2>
          <p>{completed} of {steps.length} steps completed</p>
        </div>
        {onClose && <button type="button" className={styles.close} onClick={onClose} aria-label="Close getting started" title="Close getting started"><X size={17} aria-hidden="true" /></button>}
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
                {!step.done && step.href && <Link className={styles.action} href={step.href}>{step.action}</Link>}
              </div>
            </li>
          );
        })}
      </ol>
    </section>
  );
}
