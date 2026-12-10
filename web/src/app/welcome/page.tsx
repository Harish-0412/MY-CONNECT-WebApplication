import type { Metadata } from "next";
import Link from "../../components/app-link";
import DirectoryTour from "./directory-tour";
import FeatureCards from "./feature-cards";
import DotField from "./dot-field";
import EngagementPlans from "./engagement-plans";
import { ProjectInvitation, ProjectStory } from "./project-story";
import LandingNav from "./landing-nav";
import SectionStroke from "./section-stroke";
import WorkspacePreview from "./workspace-preview";
import styles from "./welcome.module.css";

export const metadata: Metadata = {
  title: "MY CONNECT | Workforce across branches",
  description: "A shared workforce directory for multi-branch telecalling teams.",
};

export default function Welcome() {
  return (
    <div id="welcome-top" className={styles.page}>
      <a className="skip-link" href="#overview">Skip to overview</a>
      <LandingNav />
      <SectionStroke />
      <main id="overview">
        <section className={styles.hero} aria-labelledby="intro">
          <div className={styles.heroCopy}>
            <p className={styles.kicker}>MY CONNECT · Workforce management</p>
            <h1 id="intro">One workforce directory for <em>every branch.</em></h1>
            <p className={styles.intro}>A shared workspace for telecalling teams to manage people, team assignments, and access across branches.</p>
            <div className={styles.heroActions}>
              <Link className={styles.cta} href={process.env.NEXT_PUBLIC_PAGES_PREVIEW === "true" ? "/" : "/signin"}>Open workspace <span aria-hidden="true">↗</span></Link>
              {process.env.NEXT_PUBLIC_PAGES_PREVIEW !== "true" && (
                <Link className={styles.secondaryCta} href="/register">Create workspace</Link>
              )}
            </div>
          </div>
          <DotField />

        </section>
        <FeatureCards />
        <div id="tour" tabIndex={-1} className={styles.productGrid}>
          <DirectoryTour />
          <WorkspacePreview />
        </div>
        <ProjectStory />
        <ProjectInvitation />
        <EngagementPlans />
        <section id="access" tabIndex={-1} className={styles.access} aria-labelledby="access-heading">
          <div><p className={styles.kicker}>Account access</p><h2 id="access-heading">Getting started</h2></div>
          <div>
            <details><summary>How do I join my team?</summary><p>Your administrator creates your workforce account. Follow the activation link in your invitation to set your password.</p></details>
            <details><summary>Which employees can I see?</summary><p>Your assigned role sets your directory scope. Administrators oversee their organization or branch, team leaders see their team, and employees see their own profile.</p></details>
            <details><summary>How do I recover my account?</summary><p>Use your registered account email to <Link href="/forgot-password">request a password reset</Link>.</p></details>
          </div>
        </section>
      </main>
      <footer className={styles.footer}><div><p className={styles.kicker}>MY CONNECT</p><h2>Your team awaits.</h2><a className={styles.credit} href="https://skiper-ui.com/v1/skiper19">Scroll effect by Skiper UI</a></div><Link className={styles.cta} href={process.env.NEXT_PUBLIC_PAGES_PREVIEW === "true" ? "/" : "/signin"}>Enter workspace <span aria-hidden="true">↗</span></Link></footer>
    </div>
  );
}
