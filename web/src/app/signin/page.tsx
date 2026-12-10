import LiveWorkspace from "../../components/live-workspace";

export default async function SignInPage({ searchParams }: { searchParams: Promise<{ auth?: string }> }) {
  if (process.env.NEXT_PUBLIC_PAGES_PREVIEW === "true") return <LiveWorkspace signInPage />;
  return <LiveWorkspace signInPage legacy={(await searchParams).auth === "legacy"} />;
}
