import { notFound } from "next/navigation";
import Workspace from "../../components/workspace";

export const dynamic = "force-dynamic";

export default function DemoPage() {
  if (process.env.PHASE0_DEMO_SESSIONS !== "true") notFound();
  return <Workspace />;
}
