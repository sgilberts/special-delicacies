import { spawnSync } from "node:child_process";
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { ensurePlatform } from "./ensure-platform.mjs";

const CLI_MAP = {
  tsc: "../node_modules/typescript/bin/tsc",
  vite: "../node_modules/vite/bin/vite.js",
  oxlint: "../node_modules/oxlint/bin/oxlint",
};

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..");

/**
 * Runs a frontend dev CLI tool directly via Node after verifying platform binaries.
 */
export function runCli(tool, args = [], options = {}) {
  const relEntry = CLI_MAP[tool];
  if (!relEntry) {
    throw new Error(`Unknown CLI tool "${tool}". Expected one of: ${Object.keys(CLI_MAP).join(", ")}`);
  }

  ensurePlatform();

  const cliPath = fileURLToPath(new URL(relEntry, import.meta.url));
  if (!fs.existsSync(cliPath)) {
    throw new Error(`CLI entrypoint not found: ${cliPath}`);
  }

  const result = spawnSync(process.execPath, [...(options.nodeArgs ?? []), cliPath, ...args], {
    cwd: options.cwd ?? frontendRoot,
    env: options.env ?? process.env,
    stdio: "inherit",
  });

  if (result.error) throw result.error;
  return result.status ?? 1;
}

const isMain =
  process.argv[1] &&
  path.resolve(process.argv[1]) === path.resolve(fileURLToPath(import.meta.url));

if (isMain) {
  const [, , tool, ...args] = process.argv;
  if (!tool) {
    console.error("Usage: node scripts/run-cli.mjs <tsc|vite|oxlint> [...args]");
    process.exit(1);
  }
  process.exitCode = runCli(tool, args, { cwd: process.cwd() });
}
