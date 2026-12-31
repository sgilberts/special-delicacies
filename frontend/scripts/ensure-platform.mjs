import { spawnSync } from "node:child_process";
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..");
const nodeModulesDir = path.join(frontendRoot, "node_modules");

function expectedPlatformPackages(platform, arch) {
  const packages = [`@typescript/typescript-${platform}-${arch}`];

  let napiTarget = null;
  if (platform === "win32" && (arch === "x64" || arch === "arm64")) {
    napiTarget = `${platform}-${arch}-msvc`;
  } else if (platform === "darwin" && (arch === "arm64" || arch === "x64")) {
    napiTarget = `${platform}-${arch}`;
  }

  if (napiTarget) {
    packages.push(
      `@tailwindcss/oxide-${napiTarget}`,
      `@rolldown/binding-${napiTarget}`,
      `@oxlint/binding-${napiTarget}`,
      `lightningcss-${napiTarget}`,
    );
  }

  return packages;
}

function hasUsableBinShims(platform) {
  const binDir = path.join(nodeModulesDir, ".bin");
  const bins = ["tsc", "vite", "oxlint"];

  if (platform === "win32") {
    return bins.every((name) => fs.existsSync(path.join(binDir, `${name}.cmd`)));
  }

  return bins.every((name) => fs.existsSync(path.join(binDir, name)));
}

function ensurePosixBinPermissions() {
  if (process.platform === "win32") return;

  const binDir = path.join(nodeModulesDir, ".bin");
  if (!fs.existsSync(binDir)) return;

  for (const entry of fs.readdirSync(binDir)) {
    if (entry.endsWith(".cmd") || entry.endsWith(".ps1")) continue;
    const fullPath = path.join(binDir, entry);
    try {
      const stat = fs.lstatSync(fullPath);
      if (stat.isFile() && (stat.mode & 0o111) === 0) {
        fs.chmodSync(fullPath, 0o755);
      }
    } catch {
      // Ignore broken or inaccessible entries; npm ci check handles missing tools.
    }
  }
}

function findMissingRequirements() {
  const missing = [];
  if (!fs.existsSync(nodeModulesDir)) {
    missing.push("node_modules");
    return missing;
  }

  for (const pkg of expectedPlatformPackages(process.platform, process.arch)) {
    const pkgDir = path.join(nodeModulesDir, ...pkg.split("/"));
    if (!fs.existsSync(pkgDir)) {
      missing.push(pkg);
    }
  }

  if (!hasUsableBinShims(process.platform)) {
    missing.push(".bin shims");
  }

  return missing;
}

function runNpmInstall() {
  const hasLockfile = fs.existsSync(path.join(frontendRoot, "package-lock.json"));
  const npmArgs = [hasLockfile ? "ci" : "install"];
  const npmExecPath = process.env.npm_execpath;

  if (npmExecPath && fs.existsSync(npmExecPath) && /\.(c|m)?js$/i.test(npmExecPath)) {
    return spawnSync(process.execPath, [npmExecPath, ...npmArgs], {
      cwd: frontendRoot,
      stdio: "inherit",
    });
  }

  const isWin = process.platform === "win32";
  return spawnSync(isWin ? "npm.cmd" : "npm", npmArgs, {
    cwd: frontendRoot,
    stdio: "inherit",
    shell: isWin,
  });
}

/**
 * Ensures frontend/node_modules contains native binaries and CLI shims for the
 * current OS and CPU architecture (e.g. when moving or syncing between macOS and Windows).
 */
export function ensurePlatform() {
  const missing = findMissingRequirements();
  if (missing.length === 0) {
    ensurePosixBinPermissions();
    return;
  }

  console.log(
    `[ensure-platform] Preparing frontend dependencies for ${process.platform}-${process.arch} (missing: ${missing.join(", ")})...`,
  );

  const result = runNpmInstall();
  if (result.error) {
    throw result.error;
  }
  if (result.status !== 0) {
    throw new Error(
      `Failed to install frontend dependencies for ${process.platform}-${process.arch} (exit code ${result.status ?? 1}).`,
    );
  }

  ensurePosixBinPermissions();
}

const isMain =
  process.argv[1] &&
  path.resolve(process.argv[1]) === path.resolve(fileURLToPath(import.meta.url));

if (isMain) {
  ensurePlatform();
}
