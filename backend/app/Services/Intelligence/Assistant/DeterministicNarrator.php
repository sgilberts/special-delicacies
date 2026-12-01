<?php

namespace App\Services\Intelligence\Assistant;

use App\Services\Intelligence\Assistant\Contracts\AssistantNarrator;

/**
 * Phase 27 — deterministic narration of verified results.
 *
 * The default assistant is local: it states the figures the backend produced
 * and adds the calculation basis and limitations. It cannot introduce a value.
 */
final class DeterministicNarrator implements AssistantNarrator
{
    public function narrate(array $result): string
    {
        $parts = [];
        $answer = trim((string) ($result['answer'] ?? ''));

        if ($answer !== '') {
            $parts[] = $answer;
        }

        if (! empty($result['basis'])) {
            $parts[] = 'Calculation basis: '.implode(' ', $result['basis']);
        }

        if (! empty($result['assumptions'])) {
            $parts[] = 'Assumptions: '.implode(' ', $result['assumptions']);
        }

        if (! empty($result['limitations'])) {
            $parts[] = 'Limitations: '.implode(' ', $result['limitations']);
        }

        return implode("\n\n", $parts);
    }
}
