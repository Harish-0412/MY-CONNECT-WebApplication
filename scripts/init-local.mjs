import { randomBytes } from "node:crypto";
import { readFile, writeFile } from "node:fs/promises";

const templateUrl = new URL("../.env.example", import.meta.url);
const envUrl = new URL("../.env", import.meta.url);
const template = await readFile(templateUrl, "utf8");
const contents = template.replace(/GENERATE_[A-Z_]+/g, (field) => (
  field === "GENERATE_APP_KEY" ? "base64:" + randomBytes(32).toString("base64")
    : field === "GENERATE_PHONE_INDEX_KEY" ? randomBytes(32).toString("base64") : randomBytes(24).toString("hex")
));

try {
  await writeFile(envUrl, contents, { flag: "wx", mode: 0o600 });
  console.log("Created .env with local secrets.");
} catch (error) {
  if (error.code !== "EEXIST") throw error;
  console.log("Using your existing .env.");
}
