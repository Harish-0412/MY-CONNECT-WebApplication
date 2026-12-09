import Link from "next/link";
import type { ComponentPropsWithoutRef } from "react";

export default function AppLink({ href, ...props }: ComponentPropsWithoutRef<"a"> & { href: string }) {
  if (process.env.NEXT_PUBLIC_PAGES_PREVIEW === "true" && href.startsWith("/") && !href.startsWith("//")) {
    const split = href.search(/[?#]/);
    const pathname = split < 0 ? href : href.slice(0, split);
    const suffix = split < 0 ? "" : href.slice(split);
    const base = process.env.NEXT_PUBLIC_PAGES_BASE_PATH ?? "";
    // GitHub Pages serves the exported HTML directly for each directory.
    return <a href={base + pathname.replace(/\/?$/, "/") + suffix} {...props} />;
  }
  return <Link href={href} {...props} />;
}
