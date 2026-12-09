import LiveWorkspace from "../components/live-workspace";

export default async function Home({ searchParams }: { searchParams: Promise<{ auth?: string }> }) {
  if (process.env.NEXT_PUBLIC_PAGES_PREVIEW === "true") return <LiveWorkspace />;
  return <LiveWorkspace legacy={(await searchParams).auth === "legacy"} />;
}
