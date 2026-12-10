# Fix Firestore "Database not found" Error

## Problem
The browser console shows:
- `Firestore (13.4.0): Database '(default)' not found. Please check your project configuration.`
- `Failed to load resource: net::ERR_BLOCKED_BY_CLIENT`

This means Firestore is not enabled/configured in the Firebase Console for this project.

## Fix Steps

### 1. Enable Firestore in Firebase Console
1. Go to **Firebase Console** → **Project Settings**
2. Scroll to **Firestore Database** section
3. Click **Create database**
4. Select **Start in test mode** (recommended for development)
5. Choose location (closest to you, e.g., `us-central1`)
6. Click **Allow**

### 2. Add databaseURL to Firebase Config
Edit `web/src/lib/firebase.ts` and add `databaseURL`:

```typescript
const config = {
  apiKey: "AIzaSyA5jU8eVbzF-Oz-7s0TSSLRI4V8jl69l4g",
  authDomain: "my-connect-63690.firebaseapp.com",
  projectId: "my-connect-63690",
  storageBucket: "my-connect-63690.firebasestorage.app",
  messagingSenderId: "190329077421",
  appId: "1:190329077421:web:a640986bdd349e801dd024",
  // ADD THIS LINE:
  databaseURL: "https://my-connect-63690-default-rtdb.firebaseio.com",
};
```

### 3. Verify Firestore Rules
Ensure `firestore.rules` is deployed and allows the workspaceOnboarding rules:

```javascript
rules_version = '2';

service cloud.firestore {
  match /databases/{database}/documents {
    match /workspaceOnboarding/{uid} {
      function owner() {
        return request.auth != null && request.auth.uid == uid
          && request.auth.token.email_verified == true;
      }

      function validDraft() {
        let fields = ['name', 'organization', 'branch', 'timezone', 'priority'];
        let draft = request.resource.data;
        return draft.keys().hasAll(fields) && draft.keys().hasOnly(fields)
          && draft.name is string && draft.name.size() > 0 && draft.name.size() <= 150
          && draft.organization is string && draft.organization.size() > 0 && draft.organization.size() <= 150
          && draft.branch is string && draft.branch.size() > 0 && draft.branch.size() <= 150
          && draft.timezone is string && draft.timezone.size() > 0 && draft.timezone.size() <= 100
          && draft.priority in ['enquiries', 'people', 'summary'];
      }

      allow get: if owner();
      allow create, update: if owner() && validDraft();
    }
  }
}
```

### 4. Deploy Firestore Rules
Run the Firebase CLI to deploy rules:

```bash
# From the project root
firebase deploy --only firestore:rules
```

### 5. Clear Ad-Blocker Interference
If you have an ad-blocker extension (uBlock Origin, AdBlock, etc.):
- Whitelist `firebase.google.com`
- Whitelist `my-connect-63690.firebaseapp.com`
- Whitelist `firestore.googleapis.com`

### 6. Test the Sign-Up Flow
1. Visit `/register` at `http://127.0.0.1:3000`
2. Complete the registration
3. Check email for verification link
4. After verification, the workspace onboarding should load Firestore data

## Already in This Project
- `web/src/lib/firebase.ts` - Firebase app initialization (now with databaseURL)
- `firestore.rules` - Firestore security rules for `workspaceOnboarding/{uid}`
- `web/src/components/firebase-access.tsx` - UI for sign-in/registration
- `web/src/lib/api.ts` - API calls for Firebase session

After completing these steps, the "Database not found" error will disappear and Firestore will work for user settings and preferences.
