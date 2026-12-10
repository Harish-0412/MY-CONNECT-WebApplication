import { getApp, getApps, initializeApp } from "firebase/app";
import { getAuth } from "firebase/auth";
import { doc, getFirestore } from "firebase/firestore";
import { getMessaging, getToken, isSupported, onMessage, type MessagePayload } from "firebase/messaging";

const config = {
  apiKey: "AIzaSyA5jU8eVbzF-Oz-7s0TSSLRI4V8jl69l4g",
  authDomain: "my-connect-63690.firebaseapp.com",
  projectId: "my-connect-63690",
  storageBucket: "my-connect-63690.firebasestorage.app",
  messagingSenderId: "190329077421",
  appId: "1:190329077421:web:a640986bdd349e801dd024",
  // Required for Firestore Database
  databaseURL: "https://my-connect-63690-default-rtdb.firebaseio.com",
};

function firebaseApp() {
  return getApps().length ? getApp() : initializeApp(config);
}

export function firebaseAuth() {
  return getAuth(firebaseApp());
}

export const priorities = [
  { id: "enquiries", label: "Track customer enquiries" },
  { id: "people", label: "Set up my team" },
  { id: "summary", label: "Explore the workspace" },
] as const;

export type WorkspacePriority = typeof priorities[number]["id"];
export type WorkspaceDraft = {
  name: string;
  organization: string;
  branch: string;
  timezone: string;
  priority: WorkspacePriority;
};

export function onboardingDocument(uid: string) {
  return doc(getFirestore(firebaseApp()), "workspaceOnboarding", uid);
}

export async function fcmSupported(): Promise<boolean> {
  if (typeof window === "undefined" || !("Notification" in window) || !("serviceWorker" in navigator)) {
    return false;
  }
  try {
    return await isSupported();
  } catch {
    return false;
  }
}

export async function requestFcmToken(vapidKey?: string | null): Promise<{ token: string | null; reason?: string }> {
  if (!(await fcmSupported())) {
    return { token: null, reason: "This browser environment does not support push notifications." };
  }
  if (!vapidKey) {
    return { token: null, reason: "Set FIREBASE_VAPID_KEY in the API environment to mint browser FCM push tokens." };
  }
  const permission = Notification.permission === "granted"
    ? "granted"
    : await Notification.requestPermission();
  if (permission !== "granted") {
    return { token: null, reason: "Browser notification permission was denied." };
  }

  const registration = await navigator.serviceWorker.register("/firebase-messaging-sw.js");
  await navigator.serviceWorker.ready;
  const messaging = getMessaging(firebaseApp());
  const token = await getToken(messaging, { vapidKey, serviceWorkerRegistration: registration });
  if (!token) {
    return { token: null, reason: "Firebase did not return a device registration token." };
  }
  return { token };
}

export async function listenForegroundFcm(handler: (payload: MessagePayload) => void): Promise<() => void> {
  if (!(await fcmSupported())) {
    return () => {};
  }
  const messaging = getMessaging(firebaseApp());
  return onMessage(messaging, handler);
}

export function firebaseMessage(cause: unknown) {
  const code = (cause as { code?: unknown } | null)?.code;
  switch (code) {
    case "auth/invalid-credential":
    case "auth/user-not-found":
    case "auth/wrong-password":
      return "The email or password is incorrect.";
    case "auth/email-already-in-use":
      return "This email already has an account. Sign in to continue.";
    case "auth/invalid-verification-code":
      return "That code is incorrect or expired. Try the current code from your authenticator.";
    case "auth/too-many-requests":
      return "There have been too many attempts. Wait a moment and try again.";
    case "auth/network-request-failed":
    case "unavailable":
      return "The connection was interrupted. Try again.";
    case "auth/operation-not-allowed":
      return "This sign-in method is unavailable for this Firebase project. Contact your workspace administrator.";
    case "auth/unauthorized-continue-uri":
    case "auth/unauthorized-domain":
      return "This workspace address needs to be authorized for Firebase email links.";
    case "auth/requires-recent-login":
      return "Sign in again to set up your authenticator.";
    case "auth/weak-password":
    case "auth/password-does-not-meet-requirements":
      return "Choose a stronger password that meets the project's password policy.";
    case "permission-denied":
      return "Workspace preferences could not be accessed. Ask your administrator to check the Firestore setup.";
    default:
      return typeof code === "string" && code.startsWith("auth/")
        ? "Firebase could not complete this request. Try again."
        : cause instanceof Error ? cause.message : "The request could not be completed.";
  }
}
