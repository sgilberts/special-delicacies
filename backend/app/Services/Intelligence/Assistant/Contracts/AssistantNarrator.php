<?php

namespace App\Services\Intelligence\Assistant\Contracts;

/**
 * Phase 27 — the assistant narration boundary.
 *
 * A provider receives only verified figures and approved source references. It
 * may phrase the answer; it may never add, change or estimate a value.
 */
interface AssistantNarrator
{
    /**
     * @param  array<string, mixed>  $result  Verified tool result.
     * @return string
     */
    public function narrate(array $result): string;
}
