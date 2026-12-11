"use client";

import Link from "next/link";
import type { ComponentPropsWithoutRef, MouseEvent } from "react";

export default function AppLink({ href, onClick, ...props }: ComponentPropsWithoutRef<"a"> & { href: string }) {
  if (process.env.NEXT_PUBLIC_PAGES_PREVIEW === "true" && href.startsWith("/") && !href.startsWith("//")) {
    const split = href.search(/[?#]/);
    const pathname = split < 0 ? href : href.slice(0, split);
    const suffix = split < 0 ? "" : href.slice(split);
    const base = process.env.NEXT_PUBLIC_PAGES_BASE_PATH ?? "";
    // GitHub Pages serves the exported HTML directly for each directory.
    return <a href={base + pathname.replace(/\/?$/, "/") + suffix} onClick={onClick} {...props} />;
  }
  function handleClick(event: MouseEvent<HTMLAnchorElement>) {
    onClick?.(event);
    if (event.defaultPrevented || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    if (typeof window !== "undefined" && href.includes("#")) {
      const target = new URL(href, window.location.origin);
      if (target.origin === window.location.origin && target.pathname === window.location.pathname && target.search === window.location.search) {
        event.preventDefault();
        window.location.hash = target.hash;
      }
    }
  }
  return <Link href={href} onClick={handleClick} {...props} />;
}
