"use client";

import { useEffect, useRef } from "react";
import styles from "./welcome.module.css";

// Scroll-drawn SVG treatment adapted from Skiper UI 19.
// Each crossover passes through the measured seam between two sections.
export default function SectionStroke() {
  const pathRef = useRef<SVGPathElement>(null);

  useEffect(() => {
    const path = pathRef.current;
    const page = path?.ownerSVGElement?.parentElement;
    if (!page || !path) return;

    const main = page.querySelector("main")!;
    const footer = page.querySelector("footer")!;
    const sections = [...main.querySelectorAll<HTMLElement>("section"), footer];
    const reduced = matchMedia("(prefers-reduced-motion: reduce)");
    let frame = 0;
    let pageTop = 0;
    let total = 0;
    let heightSamples: number[] = [];

    const paint = () => {
      frame = 0;
      if (!heightSamples.length) return;
      const maxScroll = document.documentElement.scrollHeight - innerHeight;
      const readingY = scrollY - pageTop + innerHeight * .73;
      let drawn = total;
      if (!reduced.matches && scrollY < maxScroll - 1 && readingY < heightSamples.at(-1)!) {
        let lo = 0;
        let hi = heightSamples.length - 1;
        while (hi - lo > 1) {
          const mid = (lo + hi) >>> 1;
          if (heightSamples[mid] <= readingY) lo = mid;
          else hi = mid;
        }
        const part = Math.max(0, (readingY - heightSamples[lo]) / Math.max(.01, heightSamples[hi] - heightSamples[lo]));
        drawn = total * (lo + part) / (heightSamples.length - 1);
      }
      path.style.strokeDashoffset = String(total - drawn);
    };

    const schedule = () => { if (!frame) frame = requestAnimationFrame(paint); };
    function layout() {
      const bounds = page!.getBoundingClientRect();
      pageTop = bounds.top + scrollY;
      const width = bounds.width;
      const gutter = parseFloat(getComputedStyle(main!.firstElementChild!).paddingLeft);
      const edge = Math.max(8, gutter * .45);
      const left = edge;
      const right = width - edge;
      const hero = sections[0].getBoundingClientRect();
      const top = hero.top - bounds.top;
      const knot = Math.min(width * .07, 76, hero.height * .08);
      let x = right;
      let y = top + hero.height * .14;
      const commands = [
        `M ${x - 2.25 * knot} ${y}`,
        `c ${-knot} ${-knot}, ${-knot} ${1.3 * knot}, ${.45 * knot} ${.6 * knot}`,
        `s ${.45 * knot} ${-1.65 * knot}, ${.05 * knot} ${-.8 * knot}`,
        `s ${1.75 * knot} ${.1 * knot}, ${1.75 * knot} ${1.65 * knot}`,
      ];
      y += 1.45 * knot;

      // Two previews share a row on desktop and become separate stops on mobile.
      const seams = sections.slice(1).map(section => section.getBoundingClientRect().top - bounds.top);
      for (const seam of seams) {
        if (seam <= y + 4) continue;
        const next = x === right ? left : right;
        const turn = Math.min(28, (seam - y) * .12, gutter * .65);
        const bend = (x === right ? -1 : 1) * edge * .75;
        commands.push(
          `C ${x} ${y + (seam-y)*.34}, ${x + bend} ${seam - turn * 4}, ${x} ${seam - turn * 2}`,
          `C ${x} ${seam + turn}, ${next} ${seam - turn}, ${next} ${seam + turn * 2}`,
        );
        x = next;
        y = seam + turn * 2;
      }
      const end = bounds.height - edge;
      commands.push(`C ${x} ${y + (end-y)*.55}, ${x} ${end}, ${x === right ? x - edge : x + edge} ${end}`);
      path!.setAttribute("d", commands.join(" "));
      total = path!.getTotalLength();
      path!.style.strokeDasharray = String(total);
      // Arc length and vertical distance differ substantially at horizontal turns.
      // Cache their mapping at layout time so scrolling only updates one property.
      const count = Math.ceil(total / 12);
      let furthest = 0;
      heightSamples = Array.from({ length: count + 1 }, (_, i) => {
        furthest = Math.max(furthest, path!.getPointAtLength(total * i / count).y);
        return furthest;
      });
      schedule();
    }

    const observer = new ResizeObserver(layout);
    observer.observe(page);
    sections.forEach(section => observer.observe(section));
    window.addEventListener("scroll", schedule, { passive: true });
    reduced.addEventListener("change", schedule);
    return () => {
      observer.disconnect();
      window.removeEventListener("scroll", schedule);
      reduced.removeEventListener("change", schedule);
      cancelAnimationFrame(frame);
    };
  }, []);

  return (
    <svg aria-hidden="true" focusable="false" className={styles.sectionStroke}>
      <path ref={pathRef} fill="none" stroke="currentColor" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}
