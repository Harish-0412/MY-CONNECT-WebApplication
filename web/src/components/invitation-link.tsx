"use client";

import { useState } from "react";

export function activationUrl(token: string): string {
  return `${window.location.origin}/activate#token=${encodeURIComponent(token)}`;
}

// Shown only when the API is configured to return the raw invitation token.
export default function InvitationLink({ name, token }: { name: string; token: string }) {
  const [copied, setCopied] = useState(false);
  const url = typeof window === "undefined" ? "" : activationUrl(token);

  return (
    <div className="invitation-link" role="status">
      <p><strong>Activation link for {name}</strong></p>
      <p>The person opens this link once to set a password and activate the account. The link expires after use.</p>
      {url && <p className="invitation-url"><a href={url}>{url}</a></p>}
      <button
        type="button"
        disabled={!url}
        onClick={() => {
          void navigator.clipboard.writeText(url).then(() => setCopied(true)).catch(() => setCopied(false));
        }}
      >
        {copied ? "Link copied" : "Copy link"}
      </button>
    </div>
  );
}
