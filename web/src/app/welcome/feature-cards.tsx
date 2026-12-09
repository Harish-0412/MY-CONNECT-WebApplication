import type { CSSProperties } from "react";
import styles from "./welcome.module.css";
import motion from "./feature-cards.module.css";

const features = [
  { title: "Branch directory", text: "See where people work. Organize your workforce by branch and team so managers can find the right person.", art: styles.directoryArt },
  { title: "Team assignments", text: "Keep a record of who belongs to each team as employees join, transfer, or leave.", art: styles.teamArt },
  { title: "Account activation", text: "Invite employees into their workspace with an activation link and a role assigned by an administrator.", art: styles.activationArt },
  { title: "Role-based access", text: "Give leaders the directory they need while keeping each employee’s workspace focused on their own profile.", art: styles.roleArt },
];

export default function FeatureCards() {
  return (
    <section id="workforce" tabIndex={-1} className={motion.section} aria-labelledby="feature-heading" style={{ "--count": features.length } as CSSProperties}>
      <div className={motion.stage}>
        <div className={motion.heading}>
          <p className={styles.kicker}>Inside the workspace</p>
          <h2 id="feature-heading">How your teams<br /><em>fit together.</em></h2>
        </div>
        <div className={motion.deck}>
          {features.map(({ title, text, art }, index) => (
            <div key={title} className={motion.layer} style={{ "--index": index } as CSSProperties}>
              <article className={`${styles.feature} ${motion.card}`}>
                <div className={styles.cardText}><h3>{title}</h3><p>{text}</p></div>
                <div className={`${styles.cardArt} ${art}`} aria-hidden="true">
                  {Array.from({ length: 9 }, (_, n) => <i key={n} style={{ "--n": n } as CSSProperties} />)}
                </div>
              </article>
            </div>
          ))}
        </div>
      </div>
    </section>
  );
}
