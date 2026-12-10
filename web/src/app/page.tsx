import { cookies } from "next/headers";
import { redirect } from "next/navigation";
import LiveWorkspace from "../components/live-workspace";

export default async function Home({ searchParams }: { searchParams: Promise<{ auth?: string }> }) {
  if (process.env.NEXT_PUBLIC_PAGES_PREVIEW === "true") return <LiveWorkspace />;
  const { auth } = await searchParams;
  if (auth === "legacy") return <LiveWorkspace legacy />;
  if (auth === "signin") return <LiveWorkspace signInPage />;
  if (!(await cookies()).has("my_connect_session")) redirect("/welcome");
  return <LiveWorkspace />;
}
