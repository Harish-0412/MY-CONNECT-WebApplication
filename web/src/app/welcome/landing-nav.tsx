"use client";

import ProjectLogo from "../../components/project-logo";
import Link from "../../components/app-link";
import { useEffect, useRef } from "react";
import styles from "./landing-nav.module.css";

const destinations = [
  { href: "#workforce", label: "Workforce" },
  { href: "#tour", label: "Tour" },
  { href: "#plans", label: "Plans" },
];

export default function LandingNav() {
  const menu = useRef<HTMLDetailsElement>(null);

  useEffect(() => {
    const disclosure = menu.current!;
    const desktop = matchMedia("(min-width: 54rem)");
    function dismiss(event: PointerEvent | FocusEvent) {
      if (event.target instanceof Node && !disclosure.contains(event.target)) disclosure.open = false;
    }
    function closeOnResize() { disclosure.open = false; }
    document.addEventListener("pointerdown", dismiss);
    document.addEventListener("focusin", dismiss);
    desktop.addEventListener("change", closeOnResize);
    return () => {
      document.removeEventListener("pointerdown", dismiss);
      document.removeEventListener("focusin", dismiss);
      desktop.removeEventListener("change", closeOnResize);
    };
  }, []);

  return (
    <header className={styles.header}>
      <nav className={styles.nav} aria-label="Landing page">
        <div className={styles.capsule}>
          <a className={styles.brand} href="#welcome-top">
            <ProjectLogo />
          </a>
          {destinations.map(({ href, label }) => <a className={styles.sectionLink} key={href} href={href}>{label}</a>)}
          <details className={styles.menu} ref={menu} onKeyDown={event => {
            if (event.key === "Escape" && menu.current?.open) {
              menu.current.open = false;
              menu.current.querySelector("summary")?.focus();
            }
          }}>
            <summary>Menu <span aria-hidden="true" /></summary>
            <div className={styles.panel}>
              {[...destinations, { href: "#access", label: "Account help" }].map(({ href, label }) => (
                <a key={href} href={href} onClick={() => {
                  if (menu.current) menu.current.open = false;
                  document.querySelector<HTMLElement>(href)?.focus({ preventScroll: true });
                }}>{label}</a>
              ))}
            </div>
          </details>
          <Link className={styles.signIn} href={process.env.NEXT_PUBLIC_PAGES_PREVIEW === "true" ? "/" : "/signin"}>{process.env.NEXT_PUBLIC_PAGES_PREVIEW === "true" ? "Open demo" : "Sign in"} <span aria-hidden="true">↗</span></Link>
        </div>
        <a className={styles.help} href="#access">Account help <span aria-hidden="true">↓</span></a>
      </nav>
    </header>
  );
}
