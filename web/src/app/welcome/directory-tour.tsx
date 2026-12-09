"use client";

import { useRef, useState, type PointerEvent } from "react";
import styles from "./welcome.module.css";

const stages = [
  { title: "Find a branch", detail: "Start in the organization directory and narrow the view to the branch you manage.", label: "Branch", items: ["Bengaluru", "Pune"] },
  { title: "Choose a team", detail: "Within a branch, team membership keeps employees grouped with the people they work alongside.", label: "Team", items: ["Intake", "Outreach"] },
  { title: "Open a profile", detail: "Use the employee profile to review identity, assignment, and account information.", label: "Profile fields", items: ["Team assignment", "Account status"] },
];

export default function DirectoryTour() {
  const dialog = useRef<HTMLDialogElement>(null);
  const trail = useRef<HTMLDivElement>(null);
  const last = useRef({ x: -1000, y: -1000, index: 0 });
  const [step, setStep] = useState(0);
  const stage = stages[step];

  function stamp(event: PointerEvent<HTMLElement>) {
    if (event.pointerType !== "mouse" || !matchMedia("(prefers-reduced-motion: no-preference) and (hover: hover)").matches) return;
    const cursor = last.current;
    if (Math.hypot(event.clientX - cursor.x, event.clientY - cursor.y) < 85) return;
    const cards = trail.current?.children;
    if (!cards?.length) return;
    const card = cards[cursor.index % cards.length] as HTMLElement;
    const bounds = event.currentTarget.getBoundingClientRect();
    card.style.left = `${event.clientX - bounds.left}px`;
    card.style.top = `${event.clientY - bounds.top}px`;
    card.getAnimations().forEach(animation => animation.cancel());
    card.animate([
      { opacity: 0, transform: "translate(-50%,-30%) rotate(-6deg) scale(.8)" },
      { opacity: .9, offset: .22 },
      { opacity: 0, transform: "translate(-50%,-85%) rotate(3deg) scale(1)" },
    ], { duration: 850, easing: "ease-out" });
    last.current = { x: event.clientX, y: event.clientY, index: cursor.index + 1 };
  }

  return (
    <section className={styles.tour} onPointerMove={stamp} aria-labelledby="tour-title">
      <div className={styles.tiles} ref={trail} aria-hidden="true">{stages.map(s => <i key={s.title}>{s.label}</i>)}</div>
      <p className={styles.kicker}>Directory walkthrough</p>
      <h2 id="tour-title">From a branch<br />to a person.</h2>
      <button className={styles.cta} onClick={() => { setStep(0); dialog.current?.showModal(); }}>Explore the directory <span aria-hidden="true">↗</span></button>
      <dialog ref={dialog} className={styles.dialog} aria-labelledby="tour-dialog-title">
        <div className={styles.previewHead}><span>Directory walkthrough</span><button aria-label="Close walkthrough" onClick={() => dialog.current?.close()}>×</button></div>
        <div key={step} className={styles.slide} aria-live="polite">
          <p className={styles.kicker}>Step {step + 1} of {stages.length}</p><h3 id="tour-dialog-title">{stage.title}</h3><p>{stage.detail}</p>
          <dl><dt>{stage.label}</dt>{stage.items.map(item => <dd key={item}>{item}</dd>)}</dl>
        </div>
        <div className={styles.steps}><button disabled={step === 0} onClick={() => setStep(step - 1)}>Back</button>
          {step === stages.length - 1 ? <button onClick={() => dialog.current?.close()}>Finish</button> : <button onClick={() => setStep(step + 1)}>Next step →</button>}</div>
      </dialog>
    </section>
  );
}
