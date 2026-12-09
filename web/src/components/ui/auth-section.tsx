"use client";

import { GrainGradient } from "@paper-design/shaders-react";
import { useReducedMotion } from "motion/react";
import type { ReactNode } from "react";
import Link from "../app-link";
import ProjectLogo from "../project-logo";
import styles from "./auth-section.module.css";

export default function AuthSection({ title, description, children, aside }: {
  title: string;
  description?: string;
  children: ReactNode;
  aside?: ReactNode;
}) {
  const reduced = useReducedMotion();

  return (
    <main className={styles.page}>
      <section className={styles.formPanel} aria-labelledby="auth-title">
        <Link href="/welcome" className={styles.brand} aria-label="MY CONNECT home">
          <ProjectLogo width={44} /><span>MY CONNECT</span>
        </Link>
        <div className={styles.body}>
          <header className={styles.heading}>
            <h1 id="auth-title">{title}</h1>
            {description && <p>{description}</p>}
          </header>
          {children}
        </div>
      </section>
      <aside className={styles.art} data-steps={aside ? true : undefined} aria-hidden={aside ? undefined : true}>
        <GrainGradient className={styles.shader} speed={reduced ? 0 : 0.45} scale={1}
          rotation={0} offsetX={0} offsetY={0} softness={0.5} intensity={0.5} noise={0.25}
          shape="corners" frame={2854.5} colors={["#FFFFFF", "#FC7819", "#FC7819", "#FFFFFF"]}
          colorBack="#00000000" />
        {aside ?? <p>Manage your team<br />and customer enquiries.</p>}
      </aside>
    </main>
  );
}
