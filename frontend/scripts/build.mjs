import { spawnSync } from "node:child_process";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { runCli } from "./run-cli.mjs";

const scriptsDir = path.dirname(fileURLToPath(import.meta.url));
const frontendRoot = path.resolve(scriptsDir, "..");

function runNodeScript(scriptName) {
  const scriptPath = path.join(scriptsDir, scriptName);
  const result = spawnSync(process.execPath, [scriptPath], {
    cwd: frontendRoot,
    stdio: "inherit",
  });
  if (result.error) throw result.error;
  return result.status ?? 1;
}

const tscStatus = runCli("tsc", ["-b"], { cwd: frontendRoot });
if (tscStatus !== 0) {
  process.exit(tscStatus);
}

const viteStatus = runNodeScript("build-vite.mjs");
if (viteStatus !== 0) {
  process.exit(viteStatus);
}

const postbuildStatus = runNodeScript("postbuild.js");
process.exit(postbuildStatus);
