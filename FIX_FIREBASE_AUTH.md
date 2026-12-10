# Firebase Authorization Fix

## Error: "This workspace address needs to be authorized for Firebase email links"

This error (`auth/unauthorized-domain`) occurs when the Firebase project's domain is not authorized in the Firebase Console.

## Required Action

Go to **Firebase Console** → **Project Settings** → **Authentication** → **Settings** → **Authorized domains** and add:

```
my-connect-63690.firebaseapp.com
my-connect-63690.web.app
my-connect-63690.firebaseapp.com/__/auth/callback
```

Also add any custom domain if used (e.g., `auth.my-connect.com`).

## Already Completed in This Project

### Backend (API)
- `api/app/Identity/FirebaseIdentity.php` - Firebase token verification
- `api/app/Identity/InvitationService.php` - Firebase accept invitation flow
- `api/routes/api.php` - `/firebase/session` and `/firebase/accept-invitation` routes
- `api/app/Http/Controllers/RegistrationController.php` - Firebase-based registration

### Frontend (Web)
- `web/src/lib/firebase.ts` - Firebase config initialized with `my-connect-63690`
- `web/src/lib/firestore.rules` - Firestore rules for `workspaceOnboarding/{uid}`
- `web/src/components/firebase-access.tsx` - Sign in/Register/Invite/Forgot UI
- `web/src/components/ui/workspace-overview.tsx` - Onboarding tracker with Firestore preferences
- `web/src/lib/api.ts` - Firebase session/accept-invitation API calls
- Firestore `workspaceOnboarding` collection stores per-user settings:
  - `name` - administrator full name
  - `organization` - workspace name
  - `branch` - first branch
  - `timezone` - business time zone
  - `priority` - workspace priority (enquiries/people/summary)

### Database Schema (Firestore)
```javascript
collection: workspaceOnboarding
  document: { uid }
    fields: name, organization, branch, timezone, priority
```

### Authentication Flow
1. User signs in with email/password via Firebase Auth
2. Email verification sent via `sendEmailVerification`
3. On first sign-in, workspace onboarding form collects name/organization/branch/timezone/priority
4. Data stored in Firestore `workspaceOnboarding/{uid}`
5. Subsequent launches read preferences from Firestore

## What to Do Now

1. **Authorize the domain in Firebase Console**:
   - Project Settings → Authentication → Settings → Authorized domains
   - Add: `my-connect-63690.firebaseapp.com`, `my-connect-63690.web.app`
   - Save

2. **Test the signup flow**:
   - Visit `/register` or `/` 
   - Complete the registration form
   - Check email for verification link
   - After verification, workspace onboarding form appears

3. **Optional: Add custom domain** (if using own domain):
   - Verify domain ownership in Firebase
   - Add to authorized domains
   - Update `workspace-overview.tsx` timezone handling if needed

The frontend code, Firebase config, and Firestore datastore are all ready. Only the Firebase Console domain authorization is missing.
