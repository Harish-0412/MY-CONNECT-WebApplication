import Link from "../../components/app-link";
import styles from "./project-story.module.css";

const membershipSteps = [
  {
    title: "Joining a team",
    description: "An administrator assigns a branch, team, and role. The employee activates their account from an email invitation.",
  },
  {
    title: "Moving between teams",
    description: "A transfer starts a new dated membership. The employee signs in again with their updated access, and the previous assignment stays in their history.",
  },
  {
    title: "Leaving the organization",
    description: "An administrator records a reason for offboarding. Existing sessions lose access, and the employee’s past memberships remain on file.",
  },
];

export function ProjectStory() {
  return (
    <section className={styles.story} aria-labelledby="membership-heading">
      <div className={styles.storyLead}>
        <p className={styles.label}>Employee lifecycle</p>
        <h2 id="membership-heading">People move.<br /><em>History stays.</em></h2>
        <p className={styles.intro}>
          A directory shows where someone works today. MY CONNECT also keeps the
          branch, team, and role they held before.
        </p>
      </div>
      <ol className={styles.timeline} aria-label="Employee membership lifecycle">
        {membershipSteps.map(({ title, description }) => (
          <li key={title}>
            <h3>{title}</h3>
            <p>{description}</p>
          </li>
        ))}
      </ol>
    </section>
  );
}

export function ProjectInvitation() {
  return (
    <section className={styles.invitation} aria-labelledby="invitation-heading">
      <h2 id="invitation-heading">
        <span className={styles.line}><span>Want to use</span></span>{" "}
        <span className={styles.line}><span>MY CONNECT?</span></span>
      </h2>
      <div className={styles.links}>
        <a href="#plans" className={styles.primary}>Explore rollout options <span aria-hidden="true">↓</span></a>
        <Link href="/" className={styles.secondary}>Open workspace <span aria-hidden="true">↗</span></Link>
      </div>
    </section>
  );
}
