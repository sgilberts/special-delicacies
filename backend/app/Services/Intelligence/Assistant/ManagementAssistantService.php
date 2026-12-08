<?php

namespace App\Services\Intelligence\Assistant;

use App\Models\IntelligenceAssistantExchange;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Intelligence\Assistant\Contracts\AssistantNarrator;
use App\Services\Intelligence\Culinary\CulinaryIntelligenceService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Phase 27 — the management assistant.
 *
 * Workflow: authenticate (route middleware) → resolve permissions → match an
 * allowlisted tool → validate parameters → execute through a backend reporting
 * service (authorization re-checked immediately before the query) → return the
 * verified result with its sources → record the exchange.
 *
 * The assistant never receives database access, never generates SQL and never
 * performs a consequential business action.
 */
class ManagementAssistantService
{
    public function __construct(
        private readonly QuestionGuard $guard,
        private readonly AssistantToolRegistry $registry,
        private readonly AssistantNarrator $narrator,
        private readonly AuditService $audit,
        private readonly CulinaryIntelligenceService $culinary,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function ask(User $user, array $input): array
    {
        $started = microtime(true);
        $inspection = $this->guard->inspect((string) ($input['question'] ?? ''));
        $provider = $this->providerStatus();

        if ($inspection['blocked']) {
            return $this->record($user, $inspection, null, 'unsupported', [], [
                'status' => 'unsupported',
                'answer' => (string) $inspection['reason'],
                'figures' => [],
                'sources' => [],
                'basis' => [],
                'assumptions' => [],
                'limitations' => ['Only approved reporting tools may be used.'],
                'warnings' => [],
            ], $started, $provider);
        }

        if ($provider['status'] !== 'available') {
            return $this->record($user, $inspection, null, 'provider_unavailable', [], [
                'status' => 'provider_unavailable',
                'answer' => 'The configured AI provider is not available. No question was sent to an external service.',
                'figures' => [],
                'sources' => [],
                'basis' => [],
                'assumptions' => [],
                'limitations' => ['No external provider is enabled without owner approval.'],
                'warnings' => [],
            ], $started, $provider);
        }

        $match = $this->registry->match($inspection['question']);

        if ($match === null) {
            // Culinary questions — recipes, cuisines, ingredients, menu ideas and
            // their follow-ups — are answered by the culinary workspace, so the
            // assistant covers the kitchen as well as the reporting tools.
            if ($this->looksCulinary($inspection['question'], $input)) {
                return $this->recordCulinary(
                    $user,
                    $inspection,
                    $this->culinary->ask($this->culinaryInput($inspection['question'], $input)),
                    $started,
                    $provider,
                );
            }

            // A follow-up on a previous reporting answer keeps the conversation
            // usable without loosening the tool allowlist: the tool is read from
            // the caller's own history and re-executed under the caller's own
            // permissions.
            $followUp = $this->followUp($user, $inspection['question'], $input['history'] ?? []);

            if ($followUp !== null) {
                return $this->record(
                    $user,
                    $inspection,
                    $followUp['tool'],
                    $followUp['status'],
                    $followUp['params'],
                    $followUp['result'],
                    $started,
                    $provider,
                );
            }

            return $this->record($user, $inspection, null, 'unsupported', [], [
                'status' => 'unsupported',
                'answer' => 'That question does not match an approved reporting tool. Try one of the example questions.',
                'figures' => [],
                'sources' => [],
                'basis' => [],
                'assumptions' => [],
                'limitations' => ['The assistant answers only through an allowlist of approved reporting tools.'],
                'warnings' => [],
            ], $started, $provider);
        }

        $params = $this->parameters($inspection['question'], $input);
        $result = $this->registry->execute($user, $match['slug'], $params);

        $status = match ($result['status'] ?? 'unsupported') {
            'ok' => 'answered',
            'insufficient_data' => 'insufficient_data',
            'denied' => 'denied',
            default => 'unsupported',
        };

        return $this->record($user, $inspection, $match['slug'], $status, $params, $result, $started, $provider);
    }

    /**
     * @return array<string, mixed>
     */
    public function status(User $user): array
    {
        $provider = $this->providerStatus();

        return [
            'provider' => $provider,
            'tools' => $this->registry->availableFor($user),
            'notes' => [
                'The assistant is advisory. It cannot change a price, menu, recipe, payment, reservation, contract, production schedule or purchase order.',
                'Answers come only from approved backend reporting tools with your existing permissions.',
                'Customer and student personal data is not sent to any external service.',
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function history(User $user): array
    {
        return IntelligenceAssistantExchange::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit((int) config('intelligence.assistant.history_limit', 50))
            ->get()
            ->map(fn (IntelligenceAssistantExchange $exchange): array => [
                'reference' => $exchange->reference,
                'question' => $exchange->question,
                'tool' => $exchange->tool,
                'status' => $exchange->status,
                'answer' => $exchange->response['answer'] ?? null,
                'created_at' => $exchange->created_at?->toDateTimeString(),
            ])->all();
    }

    /**
     * @param  array<string, mixed>  $inspection
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $provider
     * @return array<string, mixed>
     */
    private function record(
        User $user,
        array $inspection,
        ?string $tool,
        string $status,
        array $params,
        array $result,
        float $started,
        array $provider,
    ): array {
        $answer = $this->narrator->narrate($result);
        $duration = (int) round((microtime(true) - $started) * 1000);

        $exchange = IntelligenceAssistantExchange::create([
            'reference' => (string) Str::uuid(),
            'user_id' => $user->id,
            'question' => Str::limit($inspection['question'], 500, ''),
            'tool' => $tool,
            'status' => $status,
            'parameters' => $params === [] ? null : $params,
            'sources' => $result['sources'] ?? [],
            'response' => [
                'answer' => $answer,
                'figures' => $result['figures'] ?? [],
                'period' => $result['period'] ?? null,
            ],
            'provider' => $provider['name'],
            'duration_ms' => $duration,
        ]);

        $this->audit->log($user, 'intelligence.assistant_question', 'Management assistant question answered', $exchange, null, [
            'tool' => $tool,
            'status' => $status,
            'prompt_injection_flagged' => $inspection['prompt_injection'],
        ]);

        return [
            'reference' => $exchange->reference,
            'status' => $status,
            'question' => $inspection['question'],
            'tool' => $tool,
            'answer' => $answer,
            'figures' => $result['figures'] ?? [],
            'currency' => $result['currency'] ?? 'GHS',
            'period' => $result['period'] ?? null,
            'sources' => $result['sources'] ?? [],
            'basis' => $result['basis'] ?? [],
            'assumptions' => $result['assumptions'] ?? [],
            'limitations' => $result['limitations'] ?? [],
            'warnings' => $result['warnings'] ?? [],
            // Present only for a follow-up; it states whether a comparison was
            // actually measured or is unavailable, so no figure is ever implied.
            'comparison' => $result['comparison'] ?? null,
            'provider' => $provider,
            'prompt_injection_flagged' => $inspection['prompt_injection'],
            'duration_ms' => $duration,
            'created_at' => $exchange->created_at?->toDateTimeString(),
        ];
    }

    /**
     * Resolve a follow-up against the previous answer in the caller's own
     * history.
     *
     * The previous answer's tool is the only tool a follow-up may use, and it
     * is re-executed through the registry, which re-checks authorization. A
     * comparison is reported as measured only when that tool actually returned
     * figures for the comparison window; otherwise it is reported as
     * unavailable and no figure is produced.
     *
     * @param  mixed  $history
     * @return array{tool:string,status:string,params:array<string,mixed>,result:array<string,mixed>}|null
     */
    private function followUp(User $user, string $question, mixed $history): ?array
    {
        if (! is_array($history) || $history === []) {
            return null;
        }

        /** @var array<string, mixed>|null $previous */
        $previous = null;

        foreach (array_reverse($history) as $entry) {
            if (is_array($entry) && is_string($entry['tool'] ?? null) && (string) $entry['tool'] !== '') {
                $previous = $entry;
                break;
            }
        }

        if ($previous === null) {
            return null;
        }

        $tool = (string) $previous['tool'];

        // Culinary answers are resolved by the culinary workspace itself, and a
        // history entry may only name a tool that is actually on the allowlist.
        if (str_starts_with($tool, 'culinary.') || ! array_key_exists($tool, $this->registry->tools())) {
            return null;
        }

        $lower = strtolower($question);

        $wantsComparison = str_contains($lower, 'compare') || str_contains($lower, 'versus')
            || str_contains($lower, ' vs ') || str_contains($lower, 'last week') || str_contains($lower, 'last month');
        $wantsAdvice = str_contains($lower, 'what should') || str_contains($lower, 'do next')
            || str_contains($lower, 'next step') || str_contains($lower, 'action plan') || str_contains($lower, 'recommend');
        $wantsExplanation = str_contains($lower, 'explain') || str_contains($lower, 'what caused') || str_contains($lower, 'why');

        if (! $wantsComparison && ! $wantsAdvice && ! $wantsExplanation) {
            return null;
        }

        if ($wantsComparison) {
            return $this->comparisonFollowUp($user, $tool, $previous);
        }

        return $this->explanationFollowUp($tool, $previous, $wantsAdvice);
    }

    /**
     * Re-run the previous approved tool for last week and report whether the
     * comparison was actually measured.
     *
     * @param  array<string, mixed>  $previous
     * @return array{tool:string,status:string,params:array<string,mixed>,result:array<string,mixed>}
     */
    private function comparisonFollowUp(User $user, string $tool, array $previous): array
    {
        $timezone = (string) config('app.timezone', 'Africa/Accra');
        $lastWeek = CarbonImmutable::now($timezone)->subWeek();

        $params = [
            'preset' => 'custom',
            'from' => $lastWeek->startOfWeek(CarbonImmutable::MONDAY)->toDateString(),
            'to' => $lastWeek->endOfWeek(CarbonImmutable::SUNDAY)->toDateString(),
            'horizon_days' => 14,
        ];

        $previousSide = [
            'period' => is_array($previous['period'] ?? null) ? $previous['period'] : null,
            'figures' => is_array($previous['figures'] ?? null) ? $previous['figures'] : [],
        ];

        $result = $this->registry->execute($user, $tool, $params);
        $outcome = (string) ($result['status'] ?? 'unsupported');

        if ($outcome === 'denied') {
            return [
                'tool' => $tool,
                'status' => 'denied',
                'params' => $params,
                'result' => [
                    'status' => 'denied',
                    'answer' => 'You do not have permission to run the '.$tool.' tool for the comparison period, so no comparison is shown.',
                    'figures' => [],
                    'currency' => 'GHS',
                    'period' => null,
                    'sources' => [],
                    'basis' => ['A comparison re-runs the previous approved tool; your permissions did not allow it.'],
                    'assumptions' => [],
                    'limitations' => ['No comparison figure is estimated or inferred.'],
                    'warnings' => [],
                    'comparison' => [
                        'status' => 'denied',
                        'tool' => $tool,
                        'basis' => 'not_measured',
                        'previous' => $previousSide,
                        'current' => null,
                    ],
                ],
            ];
        }

        if ($outcome !== 'ok') {
            return [
                'tool' => $tool,
                'status' => 'insufficient_data',
                'params' => $params,
                'result' => [
                    'status' => 'insufficient_data',
                    'answer' => 'A comparison needs a measured result from the '.$tool.' tool for last week, and that tool returned no usable figures for that period. No comparison figure is shown because none was calculated.',
                    'figures' => [],
                    'currency' => 'GHS',
                    'period' => is_array($result['period'] ?? null) ? $result['period'] : null,
                    'sources' => [],
                    'basis' => ['The same approved tool was run for last week and did not produce a comparable result.'],
                    'assumptions' => [],
                    'limitations' => ['No comparison figure is estimated, projected or inferred.'],
                    'warnings' => is_array($result['warnings'] ?? null) ? $result['warnings'] : [],
                    'comparison' => [
                        'status' => 'unavailable',
                        'tool' => $tool,
                        'basis' => 'not_measured',
                        'previous' => $previousSide,
                        'current' => null,
                    ],
                ],
            ];
        }

        $result['basis'] = array_merge(
            ['The comparison re-runs the same approved tool ('.$tool.') for last week, so both figures are measured rather than estimated.'],
            is_array($result['basis'] ?? null) ? $result['basis'] : [],
        );
        $result['comparison'] = [
            'status' => 'measured',
            'tool' => $tool,
            'basis' => 'measured_by_same_tool',
            'previous' => $previousSide,
            'current' => [
                'period' => is_array($result['period'] ?? null) ? $result['period'] : null,
                'figures' => is_array($result['figures'] ?? null) ? $result['figures'] : [],
            ],
        ];

        return ['tool' => $tool, 'status' => 'answered', 'params' => $params, 'result' => $result];
    }

    /**
     * Explain or advise on the previous answer without running a new query.
     *
     * @param  array<string, mixed>  $previous
     * @return array{tool:string,status:string,params:array<string,mixed>,result:array<string,mixed>}
     */
    private function explanationFollowUp(string $tool, array $previous, bool $wantsAdvice): array
    {
        $previousAnswer = trim((string) ($previous['answer'] ?? ''));
        $period = is_array($previous['period'] ?? null) ? trim((string) ($previous['period']['label'] ?? '')) : '';
        $figures = is_array($previous['figures'] ?? null) ? $previous['figures'] : [];

        $summary = [
            'Your previous answer came from the '.$tool.' tool'.($period !== '' ? ' for '.$period : '').'.',
            $previousAnswer !== '' ? 'It reported: '.Str::limit($previousAnswer, 600, '…') : null,
            $wantsAdvice
                ? 'Advisory next steps: confirm those figures against the underlying report, concentrate on the largest deviation it shows, and set one measurable target for the next period. This assistant cannot change a price, menu, recipe, stock level or order.'
                : 'Re-read that answer with its calculation basis before acting on it.',
        ];

        return [
            'tool' => $tool,
            'status' => 'answered',
            'params' => [],
            'result' => [
                'status' => 'ok',
                'answer' => implode(' ', array_filter($summary)),
                'figures' => $figures,
                'currency' => 'GHS',
                'period' => is_array($previous['period'] ?? null) ? $previous['period'] : null,
                'sources' => [],
                'basis' => ['Follow-up on your previous answer; no new query was run.'],
                'assumptions' => [],
                'limitations' => ['Advisory guidance derived from the previous measured answer — it is not a new measurement.'],
                'warnings' => [],
                'comparison' => [
                    'status' => 'not_requested',
                    'tool' => $tool,
                    'basis' => 'previous_answer_only',
                    'previous' => [
                        'period' => is_array($previous['period'] ?? null) ? $previous['period'] : null,
                        'figures' => $figures,
                    ],
                    'current' => null,
                ],
            ],
        ];
    }

    /**
     * Resolve the reporting window and forecast horizon from the question.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function parameters(string $question, array $input): array
    {
        $timezone = (string) config('app.timezone', 'Africa/Accra');
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $lower = strtolower($question);

        $from = isset($input['from']) && is_string($input['from']) ? $input['from'] : null;
        $to = isset($input['to']) && is_string($input['to']) ? $input['to'] : null;

        if ($from !== null && $to !== null) {
            $days = CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) + 1;
            if ($days > (int) config('intelligence.assistant.max_range_days', 366)) {
                throw ValidationException::withMessages(['to' => 'Ask about a range of at most 366 days.']);
            }

            return [
                'preset' => 'custom',
                'from' => $from,
                'to' => $to,
                'horizon_days' => $this->horizon($lower),
            ];
        }

        $period = match (true) {
            str_contains($lower, 'last month') => [
                'preset' => 'custom',
                'from' => $today->subMonthNoOverflow()->startOfMonth()->toDateString(),
                'to' => $today->subMonthNoOverflow()->startOfMonth()->endOfMonth()->toDateString(),
            ],
            str_contains($lower, 'last week') => [
                'preset' => 'custom',
                'from' => $today->subWeek()->startOfWeek(CarbonImmutable::MONDAY)->toDateString(),
                'to' => $today->subWeek()->endOfWeek(CarbonImmutable::SUNDAY)->toDateString(),
            ],
            str_contains($lower, 'today') => ['preset' => 'today'],
            str_contains($lower, 'this week') => ['preset' => 'this_week'],
            str_contains($lower, 'this quarter') => ['preset' => 'this_quarter'],
            default => ['preset' => 'this_month'],
        };

        return $period + ['horizon_days' => $this->horizon($lower)];
    }

    private function horizon(string $question): int
    {
        if (preg_match('/next\s+(\d{1,2})\s+days?/', $question, $matches) === 1) {
            return max(1, min(56, (int) $matches[1]));
        }

        if (str_contains($question, 'next month')) {
            return 30;
        }

        return str_contains($question, 'next week') ? 7 : 14;
    }

    /** @return array{name:string,status:string,external:bool,label:string} */
    private function providerStatus(): array
    {
        $provider = (string) config('intelligence.assistant.provider', 'local');
        $externalEnabled = (bool) config('intelligence.assistant.external_enabled', false);

        if ($provider !== 'local') {
            return [
                'name' => $provider,
                'status' => $externalEnabled ? 'unavailable' : 'unavailable',
                'external' => true,
                'label' => 'External provider configured but no approved adapter is installed; the local assistant is not used.',
            ];
        }

        return [
            'name' => 'local_deterministic',
            'status' => 'available',
            'external' => false,
            'label' => 'Local deterministic assistant (no external provider)',
        ];
    }

    /**
     * Does this question belong to the culinary workspace?
     *
     * A question that names a dish, cuisine, ingredient or cooking task is
     * culinary; a follow-up inside a culinary conversation stays culinary even
     * when it is as short as "what about the second one?".
     *
     * @param  array<string, mixed>  $input
     */
    private function looksCulinary(string $question, array $input): bool
    {
        $needle = mb_strtolower($question);

        $terms = [
            'recipe', 'ingredient', 'cook', 'cuisine', 'dish', 'menu idea', 'meal plan', 'plating',
            'allergen', 'vegetarian', 'vegan', 'gluten', 'substitut', 'ghanaian', 'chinese', 'italian',
            'continental', 'jollof', 'banku', 'waakye', 'groundnut', 'kontomire', 'breakfast menu',
            'lunch menu', 'dinner menu', 'portion', 'storage', 'how do i prepare', 'what goes with',
        ];

        foreach ($terms as $term) {
            if (str_contains($needle, $term)) {
                return true;
            }
        }

        foreach ((array) ($input['history'] ?? []) as $turn) {
            if (is_array($turn) && ! empty($turn['dish_ids'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function culinaryInput(string $question, array $input): array
    {
        $history = [];

        foreach ((array) ($input['history'] ?? []) as $turn) {
            if (! is_array($turn)) continue;
            $history[] = [
                'role' => ($turn['role'] ?? 'user') === 'assistant' ? 'assistant' : 'user',
                'content' => (string) ($turn['content'] ?? ''),
                'dish_ids' => array_values(array_map('strval', (array) ($turn['dish_ids'] ?? []))),
            ];
        }

        return [
            'question' => $question,
            'dish_id' => isset($input['dish_id']) && is_string($input['dish_id']) ? $input['dish_id'] : null,
            'cuisine' => isset($input['cuisine']) && is_string($input['cuisine']) ? $input['cuisine'] : null,
            'meal_type' => isset($input['meal_type']) && is_string($input['meal_type']) ? $input['meal_type'] : null,
            'history' => $history,
        ];
    }

    /**
     * Record and return a culinary answer in the assistant envelope, keeping the
     * structured sections and draft dishes the culinary workspace produced.
     *
     * @param  array<string, mixed>  $inspection
     * @param  array<string, mixed>  $culinary
     * @param  array<string, mixed>  $provider
     * @return array<string, mixed>
     */
    private function recordCulinary(User $user, array $inspection, array $culinary, float $started, array $provider): array
    {
        $duration = (int) round((microtime(true) - $started) * 1000);
        $answer = (string) ($culinary['answer'] ?? '');

        $exchange = IntelligenceAssistantExchange::create([
            'reference' => (string) Str::uuid(),
            'user_id' => $user->id,
            'question' => Str::limit($inspection['question'], 500, ''),
            'tool' => 'culinary.intelligence',
            'status' => 'answered',
            'parameters' => null,
            'sources' => $culinary['sources'] ?? [],
            'response' => [
                'answer' => $answer,
                'figures' => [],
                'period' => null,
                'sections' => $culinary['sections'] ?? [],
                'dish_ids' => $culinary['dish_ids'] ?? [],
            ],
            'provider' => ($culinary['mode'] ?? 'offline') === 'online' ? 'culinary_provider' : 'culinary_offline',
            'duration_ms' => $duration,
        ]);

        $this->audit->log($user, 'intelligence.assistant_question', 'Culinary assistant question answered', $exchange, null, [
            'tool' => 'culinary.intelligence',
            'status' => 'answered',
            'mode' => $culinary['mode'] ?? 'offline',
        ]);

        return [
            'reference' => $exchange->reference,
            'status' => 'answered',
            'question' => $inspection['question'],
            'tool' => 'culinary.intelligence',
            'answer' => $answer,
            'figures' => [],
            'currency' => 'GHS',
            'period' => null,
            'sources' => $culinary['sources'] ?? [],
            'basis' => [($culinary['mode'] ?? 'offline') === 'online'
                ? 'Answered by the configured AI provider with the offline reference in context.'
                : 'Answered from the bundled offline culinary reference and the restaurant settings.'],
            'assumptions' => [],
            'limitations' => $culinary['limitations'] ?? [],
            'warnings' => [],
            'provider' => $provider,
            'prompt_injection_flagged' => $inspection['prompt_injection'],
            'duration_ms' => $duration,
            'created_at' => $exchange->created_at?->toDateTimeString(),
            // Structured extras the culinary surfaces render.
            'mode' => $culinary['mode'] ?? 'offline',
            'sections' => $culinary['sections'] ?? [],
            'dishes' => $culinary['dishes'] ?? [],
            'dish_ids' => $culinary['dish_ids'] ?? [],
            'follow_ups' => $culinary['follow_ups'] ?? [],
        ];
    }
}
