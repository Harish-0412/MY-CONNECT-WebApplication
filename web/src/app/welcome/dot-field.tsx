"use client";

import { useEffect, useRef } from "react";
import styles from "./welcome.module.css";

const spacing = 7;
const radius = 88;
const lifetime = 680;
type Sample = { x: number; y: number; time: number };

export default function DotField() {
  const canvasRef = useRef<HTMLCanvasElement>(null);

  useEffect(() => {
    const canvas = canvasRef.current;
    const surface = canvas?.parentElement;
    const context = canvas?.getContext("2d");
    if (!surface || !canvas || !context) return;

    const motion = matchMedia("(hover: hover) and (pointer: fine) and (prefers-reduced-motion: no-preference)");
    const wake: Sample[] = [];
    let frame = 0;
    let width = 0;
    let height = 0;

    function reset() {
      cancelAnimationFrame(frame);
      frame = 0;
      wake.length = 0;
      context!.clearRect(0, 0, width, height);
    }

    function resize() {
      reset();
      width = surface!.clientWidth;
      height = surface!.clientHeight;
      const scale = Math.min(window.devicePixelRatio || 1, 2);
      canvas!.width = Math.round(width * scale);
      canvas!.height = Math.round(height * scale);
      context!.setTransform(scale, 0, 0, scale, 0, 0);
    }

    function draw(now: number) {
      frame = 0;
      const ctx = context!;
      ctx.clearRect(0, 0, width, height);
      while (wake.length && now - wake[0].time >= lifetime) wake.shift();
      if (!wake.length) return;

      // Repaint only the patch disturbed by each sample. Unaffected dots are CSS.
      for (const sample of wake) {
        const fade = (1 - (now - sample.time) / lifetime) ** 2;
        const left = Math.max(0, Math.floor((sample.x - radius) / spacing));
        const right = Math.min(Math.ceil(width / spacing), Math.ceil((sample.x + radius) / spacing));
        const top = Math.max(0, Math.floor((sample.y - radius) / spacing));
        const bottom = Math.min(Math.ceil(height / spacing), Math.ceil((sample.y + radius) / spacing));
        ctx.fillStyle = `rgba(70, 117, 73, ${fade * .64})`;
        ctx.beginPath();
        for (let row = top; row <= bottom; row++) {
          for (let col = left; col <= right; col++) {
            const x = (col + .5) * spacing;
            const y = (row + .5) * spacing;
            const dx = x - sample.x;
            const dy = y - sample.y;
            const distance = Math.hypot(dx, dy);
            if (distance >= radius) continue;
            const force = (1 - distance / radius) ** 2 * fade;
            const px = x + (dx - dy) * .66 * force;
            const py = y + (dy + dx) * .66 * force;
            const size = .65 + force * 1.7;
            ctx.moveTo(px + size, py);
            ctx.arc(px, py, size, 0, Math.PI * 2);
          }
        }
        ctx.fill();
      }
      frame = requestAnimationFrame(draw);
    }

    function follow(event: PointerEvent) {
      if (!motion.matches || event.pointerType !== "mouse") return;
      const bounds = canvas!.getBoundingClientRect();
      const point = { x: event.clientX - bounds.left, y: event.clientY - bounds.top, time: performance.now() };
      const last = wake.at(-1);
      if (last && Math.hypot(point.x - last.x, point.y - last.y) < 19) {
        wake[wake.length - 1] = point;
      } else {
        if (wake.length >= 6) wake.shift();
        wake.push(point);
      }
      if (!frame) frame = requestAnimationFrame(draw);
    }

    resize();
    const observer = new ResizeObserver(resize);
    observer.observe(surface);
    motion.addEventListener("change", reset);
    surface.addEventListener("pointermove", follow, { passive: true });
    return () => {
      surface.removeEventListener("pointermove", follow);
      motion.removeEventListener("change", reset);
      observer.disconnect();
      reset();
    };
  }, []);

  return <canvas ref={canvasRef} className={styles.dotField} aria-hidden="true" style={{ backgroundSize: `${spacing}px ${spacing}px` }} />;
}
