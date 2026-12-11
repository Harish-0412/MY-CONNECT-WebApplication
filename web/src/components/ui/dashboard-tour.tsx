"use client";

import { ArrowLeft, ArrowRight, Check, X } from "lucide-react";
import { AnimatePresence, motion, useReducedMotion } from "motion/react";
import { useRouter } from "next/navigation";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import type { EmployeeSession } from "../../lib/api";
import { dashboardTourSteps } from "./dashboard-tour-steps";
import styles from "./dashboard-tour.module.css";

const VERSION = "v2";
const ease = [0.16, 1, 0.3, 1] as const;

function doneKey(session: EmployeeSession) {
  return `my-connect:dashboard-tour:${VERSION}:done:${session.employee_id}:${session.role}`;
}

function activeKey(session: EmployeeSession) {
  return `my-connect:dashboard-tour:${VERSION}:active:${session.employee_id}:${session.role}`;
}

export function shouldShowFirstTimeDashboardTour(session: EmployeeSession): boolean {
  if (!session.firebase_uid) return false;
  try { return window.localStorage.getItem(doneKey(session)) !== "1"; }
  catch { return false; }
}

export function getActiveTourStep(session: EmployeeSession): number | null {
  try {
    const value = window.sessionStorage.getItem(activeKey(session));
    if (value === null) return null;
    const index = Number(value);
    return Number.isInteger(index) && index >= 0 ? index : null;
  } catch { return null; }
}

export function startDashboardTour(session: EmployeeSession): number {
  try { window.sessionStorage.setItem(activeKey(session), "0"); }
  catch { /* The open tour still works on this page. */ }
  return 0;
}

export function completeDashboardTour(session: EmployeeSession) {
  try {
    window.localStorage.setItem(doneKey(session), "1");
    window.sessionStorage.removeItem(activeKey(session));
  } catch { /* Completion remains effective for this render. */ }
}

type Geometry = {
  spot: { x: number; y: number; width: number; height: number };
  card: { x: number; y: number; placement: "top" | "bottom" | "floating"; arrowLeft: number };
};

function clamp(value: number, min: number, max: number) {
  return Math.max(min, Math.min(max, value));
}

function geometryFor(target: HTMLElement, card: HTMLElement | null): Geometry {
  const rect = target.getBoundingClientRect();
  const viewportWidth = window.innerWidth;
  const viewportHeight = window.innerHeight;
  const width = Math.min(rect.width + 16, viewportWidth - 24);
  const height = Math.min(rect.height + 16, viewportHeight - 24);
  const x = clamp(rect.left - 8, 12, viewportWidth - width - 12);
  const y = clamp(rect.top - 8, 12, viewportHeight - height - 12);
  const cardWidth = card?.offsetWidth || Math.min(448, viewportWidth - 24);
  const cardHeight = card?.offsetHeight || 310;
  const cardX = clamp(x + width / 2 - cardWidth / 2, 12, viewportWidth - cardWidth - 12);
  const below = viewportHeight - y - height;
  const placement = below >= cardHeight + 28 ? "bottom" : y >= cardHeight + 28 ? "top" : "floating";
  const cardY = placement === "bottom" ? y + height + 14
    : placement === "top" ? y - cardHeight - 14
      : clamp(viewportHeight - cardHeight - 12, 12, viewportHeight - cardHeight - 12);
  return {
    spot: { x, y, width, height },
    card: { x: cardX, y: cardY, placement, arrowLeft: clamp(x + width / 2 - cardX, 28, cardWidth - 28) },
  };
}

function atStepLocation(href: string) {
  const destination = new URL(href, window.location.origin);
  const expectedPath = destination.pathname.replace(/\/$/, "") || "/";
  const previewBase = process.env.NEXT_PUBLIC_PAGES_PREVIEW === "true" ? process.env.NEXT_PUBLIC_PAGES_BASE_PATH ?? "" : "";
  const actualPath = (window.location.pathname.startsWith(previewBase)
    ? window.location.pathname.slice(previewBase.length) : window.location.pathname).replace(/\/$/, "") || "/";
  return expectedPath === actualPath && destination.hash === window.location.hash;
}

export default function DashboardTour({ session, stepIndex, onStepChange, onFinish }: {
  session: EmployeeSession;
  stepIndex: number;
  onStepChange: (index: number) => void;
  onFinish: (returnHome: boolean) => void;
}) {
  const steps = useMemo(() => dashboardTourSteps(session), [session]);
  const index = clamp(stepIndex, 0, steps.length - 1);
  const step = steps[index];
  const [direction, setDirection] = useState(1);
  const [geometry, setGeometry] = useState<Geometry | null>(null);
  const cardRef = useRef<HTMLElement>(null);
  const router = useRouter();
  const reduced = useReducedMotion();
  const Icon = step.icon;
  const next = steps[index + 1];

  const navigate = useCallback((href: string) => {
    if (atStepLocation(href)) return;
    if (process.env.NEXT_PUBLIC_PAGES_PREVIEW === "true") {
      const base = process.env.NEXT_PUBLIC_PAGES_BASE_PATH ?? "";
      const destination = new URL(href, window.location.origin);
      window.location.assign(base + destination.pathname.replace(/\/?$/, "/") + destination.hash);
    } else if (new URL(href, window.location.origin).pathname === window.location.pathname) {
      window.location.hash = new URL(href, window.location.origin).hash;
    } else {
      router.push(href, { scroll: false });
    }
  }, [router]);

  const goTo = useCallback((nextIndex: number) => {
    const selected = clamp(nextIndex, 0, steps.length - 1);
    setDirection(selected > index ? 1 : -1);
    setGeometry(null);
    try { window.sessionStorage.setItem(activeKey(session), String(selected)); }
    catch { /* Same-page navigation continues. */ }
    onStepChange(selected);
    navigate(steps[selected].href);
  }, [index, navigate, onStepChange, session, steps]);

  useEffect(() => {
    if (!atStepLocation(step.href)) navigate(step.href);

    let highlighted: HTMLElement | null = null;
    let resizeObserver: ResizeObserver | null = null;
    let frame = 0;
    const measure = () => {
      if (!atStepLocation(step.href)) { setGeometry(null); return; }
      const target = document.querySelector<HTMLElement>(step.target)
        ?? document.querySelector<HTMLElement>('[data-tour="page-heading"]');
      if (!target) { setGeometry(null); return; }
      if (target !== highlighted) {
        highlighted = target;
        resizeObserver?.disconnect();
        resizeObserver = new ResizeObserver(measure);
        resizeObserver.observe(target);
        if (cardRef.current) resizeObserver.observe(cardRef.current);
        target.scrollIntoView({ behavior: reduced ? "instant" : "smooth", block: "center" });
        const start = performance.now();
        const follow = (now: number) => {
          setGeometry(geometryFor(target, cardRef.current));
          if (now - start < (reduced ? 40 : 650)) frame = requestAnimationFrame(follow);
        };
        frame = requestAnimationFrame(follow);
      }
      setGeometry(geometryFor(target, cardRef.current));
    };
    const observer = new MutationObserver(measure);
    observer.observe(document.body, { childList: true, subtree: true });
    measure();
    window.addEventListener("scroll", measure, { passive: true });
    window.addEventListener("resize", measure, { passive: true });
    window.addEventListener("hashchange", measure);
    return () => {
      observer.disconnect();
      resizeObserver?.disconnect();
      cancelAnimationFrame(frame);
      window.removeEventListener("scroll", measure);
      window.removeEventListener("resize", measure);
      window.removeEventListener("hashchange", measure);
    };
  }, [step.href, step.target, reduced, navigate]);

  useEffect(() => {
    cardRef.current?.focus({ preventScroll: true });
    const onKey = (event: KeyboardEvent) => {
      if (event.key === "Escape") { event.preventDefault(); onFinish(false); }
      else if (event.key === "ArrowRight") { event.preventDefault(); goTo(index + 1); }
      else if (event.key === "ArrowLeft") { event.preventDefault(); goTo(index - 1); }
      else if (event.key === "Tab" && cardRef.current) {
        const controls = [...cardRef.current.querySelectorAll<HTMLButtonElement>("button:not(:disabled)")];
        if (!controls.length) return;
        const first = controls[0];
        const last = controls[controls.length - 1];
        if (event.shiftKey && (document.activeElement === first || document.activeElement === cardRef.current)) {
          event.preventDefault(); last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
          event.preventDefault(); first.focus();
        }
      }
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [index, onFinish, goTo]);

  const fallback = { x: Math.max(12, (window.innerWidth - 448) / 2), y: Math.max(12, (window.innerHeight - 310) / 2), placement: "floating" as const, arrowLeft: 48 };
  const card = geometry?.card ?? fallback;
  const progress = (index + 1) / steps.length * 100;

  return <>
    <motion.div className={styles.backdrop} data-highlight={Boolean(geometry)} aria-hidden="true"
      initial={reduced ? false : { opacity: 0 }} animate={{ opacity: 1 }} exit={{ opacity: 0 }} />
    {geometry && <motion.div className={styles.spotlight} data-tour-step={step.id} aria-hidden="true"
      initial={reduced ? false : { opacity: 0, ...geometry.spot }}
      animate={{ opacity: 1, ...geometry.spot }}
      transition={reduced ? { duration: 0 } : { duration: .42, ease }} />}
    <motion.aside ref={cardRef} className={styles.tourCard} data-tour-step={step.id} role="dialog" aria-modal="true"
      aria-labelledby="dashboard-tour-title" aria-describedby="dashboard-tour-description" tabIndex={-1}
      initial={reduced ? false : { opacity: 0, scale: .96, x: card.x, y: card.y }}
      animate={{ opacity: 1, scale: 1, x: card.x, y: card.y }}
      transition={reduced ? { duration: 0 } : { duration: .42, ease }}>
      {geometry && card.placement !== "floating" && <motion.span className={styles.arrow}
        data-placement={card.placement} aria-hidden="true" animate={{ left: card.arrowLeft }} />}
      <div className={styles.header}>
        <span className={styles.chapter}><span className={styles.chapterDot} />{step.chapter}</span>
        <button type="button" className={styles.close} onClick={() => onFinish(false)} aria-label="Skip workspace tour"><X size={16} /></button>
      </div>
      <div className={styles.progressLabel}><span>WORKSPACE TOUR</span><span>{String(index + 1).padStart(2, "0")} / {String(steps.length).padStart(2, "0")}</span></div>
      <div className={styles.progressTrack} role="progressbar" aria-label="Tour progress" aria-valuenow={index + 1} aria-valuemin={1} aria-valuemax={steps.length}>
        <motion.span initial={false} animate={{ width: `${progress}%` }} transition={reduced ? { duration: 0 } : { duration: .42, ease }} />
      </div>
      <AnimatePresence mode="wait" initial={false}>
        <motion.div key={step.id} className={styles.content}
          initial={reduced ? false : { opacity: 0, x: direction * 18, filter: "blur(3px)" }}
          animate={{ opacity: 1, x: 0, filter: "blur(0px)" }}
          exit={reduced ? undefined : { opacity: 0, x: direction * -14, filter: "blur(3px)" }}
          transition={reduced ? { duration: 0 } : { duration: .25, ease }}>
          <span className={styles.icon}><Icon size={21} strokeWidth={1.8} aria-hidden="true" /></span>
          <h2 id="dashboard-tour-title">{step.heading}</h2>
          <p id="dashboard-tour-description">{step.description}</p>
        </motion.div>
      </AnimatePresence>
      <div className={styles.footer}>
        <button type="button" className={styles.back} disabled={index === 0} onClick={() => goTo(index - 1)}><ArrowLeft size={16} />Back</button>
        {next ? <button type="button" className={styles.next} onClick={() => goTo(index + 1)}>
          {next.chapter !== step.chapter ? `Next: ${next.chapter}` : "Next"}<ArrowRight size={16} />
        </button> : <button type="button" className={styles.next} onClick={() => onFinish(true)}><Check size={16} />Finish tour</button>}
      </div>
      <p className={styles.hint}>Use ← → to move between steps · Esc to close</p>
    </motion.aside>
  </>;
}
