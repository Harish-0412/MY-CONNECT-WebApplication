import FirebaseAccess from "../../components/firebase-access";
import { PasswordWorkflow } from "../../components/identity-forms";

export default async function Page({ searchParams }: { searchParams: Promise<{ auth?: string }> }) {
  if (process.env.NEXT_PUBLIC_PAGES_PREVIEW !== "true" && (await searchParams).auth === "legacy") {
    return <PasswordWorkflow mode="invite" />;
  }
  return <FirebaseAccess mode="invite" />;
}
