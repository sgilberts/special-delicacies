<?php

namespace App\Services\Deployment\Agents;

use App\Services\Deployment\ApprovedOperations;

/**
 * Turn the captured output of approved operations into structured data.
 *
 * The local and SSH agents share it: both run the same argv steps, so both
 * read the same output the same way. The HTTP agent parses on its own host and
 * returns the same shape.
 */
trait ParsesOperationOutput
{
    /**
     * @param  list<array{key: string, command: string, exit_code: int, output: string, ok: bool}>  $steps
     * @return array<string, mixed>
     */
    private function parse(string $operation, array $steps): array
    {
        $byKey = [];
        foreach ($steps as $step) {
            $byKey[$step['key']] = $step['output'];
        }

        return match ($operation) {
            ApprovedOperations::PROBE => [
                'versions' => [
                    'git' => $this->firstLine($byKey['git'] ?? ''),
                    'node' => $this->firstLine($byKey['node'] ?? ''),
                    'npm' => $this->firstLine($byKey['npm'] ?? ''),
                    'php' => $this->firstLine($byKey['php'] ?? ''),
                    'composer' => $this->firstLine($byKey['composer'] ?? ''),
                ],
                'project_root' => trim($byKey['worktree'] ?? ''),
            ],
            ApprovedOperations::REPO_STATUS => [
                'branch' => trim($byKey['branch'] ?? ''),
                'head' => trim($byKey['head'] ?? ''),
                'dirty' => $this->porcelain($byKey['working_tree'] ?? ''),
                'changes' => $this->changeDetails($byKey['working_tree'] ?? ''),
            ],
            ApprovedOperations::REPO_IDENTITY => ['identity' => trim($byKey['identity'] ?? '')],
            ApprovedOperations::REPO_REMOTE => [
                'remote_sha' => $this->remoteSha($byKey['remote'] ?? ''),
            ],
            ApprovedOperations::REPO_COMPARE => [
                'commits' => $this->commits($byKey['commits'] ?? ''),
                'files' => $this->files($byKey['files'] ?? ''),
            ],
            ApprovedOperations::REPO_STAGED => [
                'files' => $this->lines($byKey['staged'] ?? ''),
            ],
            ApprovedOperations::FRONTEND_INSPECT, ApprovedOperations::BACKEND_INSPECT => $this->json($byKey['inspect'] ?? ''),
            default => [],
        };
    }

    private function firstLine(string $value): string
    {
        $line = trim(strtok($value, "\n") ?: '');

        return mb_substr($line, 0, 120);
    }

    /** @return list<string> */
    private function porcelain(string $output): array
    {
        $files = [];
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            $line = rtrim($line);
            if ($line === '') {
                continue;
            }
            // `git status --porcelain` prints two status columns, a space and
            // then the path. Captured output is trimmed, so the first column
            // is lost whenever it is a space (nothing staged). Match the shape
            // instead of counting characters, or every path loses its first
            // letter.
            if (preg_match('/^\s*[A-Z?!]{1,2}\s+(.+)$/', $line, $matches) === 1) {
                $path = $matches[1];
                if (str_starts_with($path, '"')) {
                    $decoded = json_decode($path, true);
                    if (is_string($decoded)) {
                        $path = $decoded;
                    }
                }
                $files[] = $path;
            }
        }

        return array_values(array_unique($files));
    }

    private function remoteSha(string $output): string
    {
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            $parts = preg_split('/\s+/', trim($line)) ?: [];
            if (count($parts) >= 2 && preg_match('/^[0-9a-f]{7,40}$/', $parts[0]) === 1) {
                return $parts[0];
            }
        }

        return '';
    }

    /** @return list<array{path: string, index: string, worktree: string, kind: string}> */
    private function changeDetails(string $output): array
    {
        $changes = [];
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            $index = $line[0] ?? ' ';
            $worktree = $line[1] ?? ' ';
            $path = trim(substr($line, 2));
            if (str_starts_with($path, '"')) {
                $decoded = json_decode($path, true);
                if (is_string($decoded)) {
                    $path = $decoded;
                }
            }
            $kind = ($index === '?' || $worktree === '?') ? 'untracked'
                : (($index !== ' ' && $worktree === ' ') ? 'staged'
                    : (($index === ' ' && $worktree !== ' ') ? 'unstaged' : 'staged_and_unstaged'));
            $changes[] = ['path' => $path, 'index' => $index, 'worktree' => $worktree, 'kind' => $kind];
        }

        return $changes;
    }

    /** @return list<array<string, mixed>> */
    private function commits(string $output): array
    {
        $commits = [];
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            $parts = explode("\x1f", $line);
            if (count($parts) < 5) {
                continue;
            }
            $commits[] = [
                'sha' => $parts[0],
                'short_sha' => $parts[1],
                'author' => $parts[2],
                'date' => $parts[3],
                'message' => $parts[4],
                'url' => null,
            ];
        }

        return $commits;
    }

    /** @return list<array{filename: string, status: string, additions: int, deletions: int}> */
    private function files(string $output): array
    {
        $map = ['A' => 'added', 'M' => 'modified', 'D' => 'deleted', 'R' => 'renamed', 'C' => 'copied', 'T' => 'modified'];

        $files = [];
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            $line = rtrim($line);
            if ($line === '') {
                continue;
            }
            $parts = preg_split('/\t/', $line) ?: [];
            $code = substr((string) ($parts[0] ?? 'M'), 0, 1);
            $filename = (string) end($parts);
            if ($filename === '') {
                continue;
            }
            $files[] = [
                'filename' => $filename,
                'status' => $map[$code] ?? 'modified',
                'additions' => 0,
                'deletions' => 0,
            ];
        }

        return $files;
    }

    /** @return list<string> */
    private function lines(string $output): array
    {
        $items = [];
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') {
                $items[] = $line;
            }
        }

        return $items;
    }

    /** @return array<string, mixed> */
    private function json(string $output): array
    {
        $decoded = json_decode(trim($output), true);

        return is_array($decoded) ? $decoded : [];
    }
}
