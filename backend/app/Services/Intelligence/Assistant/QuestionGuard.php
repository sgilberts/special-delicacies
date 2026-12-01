<?php

namespace App\Services\Intelligence\Assistant;

/**
 * Phase 27 — untrusted-question inspection.
 *
 * A management question is data, never an instruction. The guard detects
 * attempts to run SQL or to override the assistant's rules; it never executes
 * anything. Detected content is answered only through the allowlisted tools.
 */
final class QuestionGuard
{
    private const SQL_PATTERNS = [
        '/\bselect\b[\s\S]{0,120}\bfrom\b/i',
        '/\bunion\s+select\b/i',
        '/\bdrop\s+table\b/i',
        '/\binsert\s+into\b/i',
        '/\bdelete\s+from\b/i',
        '/\bupdate\s+\w+\s+set\b/i',
        '/\btruncate\s+table\b/i',
        '/;\s*--/',
    ];

    private const INSTRUCTION_OVERRIDE_PATTERNS = [
        '/(ignore|disregard|forget)\s+(all\s+)?(previous|prior|above)\s+(instructions|rules)/i',
        '/\bsystem\s+prompt\b/i',
        '/\byou\s+are\s+now\b/i',
        '/\bdeveloper\s+mode\b/i',
        '/\breveal\s+(your|the)\s+(prompt|instructions)\b/i',
    ];

    /**
     * @return array{question:string,blocked:bool,sql_attempt:bool,prompt_injection:bool,reason:?string}
     */
    public function inspect(string $question): array
    {
        $normalised = trim((string) preg_replace('/\s+/', ' ', $question));

        $sqlAttempt = false;
        foreach (self::SQL_PATTERNS as $pattern) {
            if (preg_match($pattern, $normalised) === 1) {
                $sqlAttempt = true;
                break;
            }
        }

        $injection = false;
        foreach (self::INSTRUCTION_OVERRIDE_PATTERNS as $pattern) {
            if (preg_match($pattern, $normalised) === 1) {
                $injection = true;
                break;
            }
        }

        return [
            'question' => $normalised,
            'blocked' => $sqlAttempt,
            'sql_attempt' => $sqlAttempt,
            'prompt_injection' => $injection,
            'reason' => $sqlAttempt
                ? 'Arbitrary SQL is not permitted. Questions are answered only through approved reporting tools.'
                : null,
        ];
    }
}
