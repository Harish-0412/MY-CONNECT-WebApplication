import type { NextConfig } from "next";
import path from "node:path";

const pagesPreview = process.env.NEXT_PUBLIC_PAGES_PREVIEW === "true";
const pagesBasePath = process.env.PAGES_BASE_PATH ?? "/MY-CONNECT-WebApplication";

// Local development without the Compose gateway: forward the same-origin API
// paths that Caddy serves in containers to a directly running Laravel API.
const apiProxy = process.env.MY_CONNECT_API_PROXY
  ?? (process.env.NODE_ENV === "development" ? "http://127.0.0.1:8080" : undefined);

const config: NextConfig = {
  allowedDevOrigins: ["127.0.0.1", "localhost"],
  output: pagesPreview ? "export" : "standalone",
  ...(apiProxy ? {
    async rewrites() {
      return [
        { source: "/api/:path*", destination: apiProxy + "/api/:path*" },
        { source: "/sanctum/:path*", destination: apiProxy + "/sanctum/:path*" },
        { source: "/up", destination: apiProxy + "/up" },
      ];
    },
  } : {}),
  ...(pagesPreview ? {
    basePath: pagesBasePath,
    env: { NEXT_PUBLIC_PAGES_BASE_PATH: pagesBasePath },
    trailingSlash: true,
    images: { unoptimized: true },
  } : {}),
  outputFileTracingRoot: path.join(import.meta.dirname, ".."),
  turbopack: { root: path.join(import.meta.dirname, "..") },
  poweredByHeader: false,
};

export default config;
