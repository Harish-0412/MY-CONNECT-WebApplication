import type { CSSProperties } from "react";
import ProjectLogo from "./project-logo";
import styles from "./login-preloader.module.css";

const tiles = Array.from({ length: 96 }, (_, i) => {
  const column = i % 12;
  const row = Math.floor(i / 12);
  return { "--delay": `${column * 12 + row * 9 + (i * 37 % 67)}ms` } as CSSProperties;
});

export default function LoginPreloader({ status }: { status: string }) {
  return (
    <div className={styles.screen} data-active={!!status} aria-hidden={!status}>
      <div className={styles.tiles} aria-hidden="true">
        {tiles.map((style, i) => <i key={i} style={style} />)}
      </div>
      <div className={styles.center}>
        <ProjectLogo width={128} />
        <p role="status">{status}</p>
        <div className={styles.pulse} aria-hidden="true"><i /><i /><i /></div>
      </div>
    </div>
  );
}
