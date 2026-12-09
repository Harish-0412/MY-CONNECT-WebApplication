import { notFound } from "next/navigation";
import { connection } from "next/server";
import LiveWorkspace from "../../components/live-workspace";
import Workspace from "../../components/workspace";

export default async function DemoPage() {
  if (process.env.NEXT_PUBLIC_PAGES_PREVIEW === "true") return <LiveWorkspace />;
  await connection();
  if (process.env.PHASE0_DEMO_SESSIONS !== "true") notFound();
  return <Workspace />;
}
