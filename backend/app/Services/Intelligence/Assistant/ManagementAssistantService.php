<?php

namespace App\Services\Intelligence\Assistant;

use App\Models\IntelligenceAssistantExchange;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Intelligence\Assistant\Contracts\AssistantNarrator;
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

        // A follow-up that refers to the previous answer keeps the conversation
        // usable without loosening the tool allowlist.
        $followUp = $match === null ? $this->followUp($user, $inspection['question'], $input['history'] ?? []) : null;

        if ($followUp !== null) {
            return $this->record($user, $inspection, $followUp['tool'], 'answered', $followUp['params'], $followUp['result'], $started, $provider);
        }

        if ($match === null) {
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

        // Culinary tools answer from the question text itself; the reporting
        // tools use the resolved reporting window instead.
        if (str_starts_with((string) $match['slug'], 'culinary.')) {
            $params['question'] = $inspection['question'];
        }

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
            'provider' => $provider,
            'prompt_injection_flagged' => $inspection['prompt_injection'],
            'duration_ms' => $duration,
            'created_at' => $exchange->created_at?->toDateTimeString(),
        ];
    }

    /**
     * A follow-up question that refers to the previous answer.
     *
     * The assistant never states a figure it did not measure: an explanation or
     * an action plan restates the previous measured result and is labelled
     * advisory, while a comparison re-runs the same approved tool for the
     * earlier period so the second figure is measured too.
     *
     * @param  User  $user
     * @param  string  $question
     * @param  mixed  $history
     * @return array<string, mixed>|null
     */
    private function followUp(User $user, string $question, mixed $history): ?array
    {
        if (! is_array($history) || empty($history)) return null;

        /** @var array<string, mixed>|null */
        $previous = null;

        foreach (array_reverse($history) as $entry) {
            if (is_array($entry) && is_string($entry['tool'] ?? null) && (string) $entry['tool'] !== '') {
                $previous = $entry;
                break;
            }
        }

        if ($previous === null) return null;

        $lower = strtolower($question);
        $wantsComparison = str_contains($lower, 'compare') || str_contains($lower, 'versus')
            || str_contains($lower, ' vs ') || str_contains($lower, 'last week') || str_contains($lower, 'last month');
        $wantsAdvice = str_contains($lower, 'what should') || str_contains($lower, 'do next') || str_contains($lower, 'next step')
            || str_contains($lower, 'action plan') || str_contains($lower, 'recommend');
        $wantsExplanation = str_contains($lower, 'explain') || str_contains($lower, 'what caused') || str_contains($lower, 'why');

        if (! $wantsComparison && ! $wantsAdvice && ! $wantsExplanation) return null;

        $tool = (string) $previous['tool'];

        if ($wantsComparison) {
            // Last week is a custom window on the approved period service, so
            // the second figure is measured by the same tool, not estimated.
            $timezone = (string) config('app.timezone', 'Africa/Accra');
            $today = CarbonImmutable::now($timezone);
            $week = $today->subWeek();
            $params = [
                'preset' => 'custom',
                'from' => $week->startOfWeek(CarbonImmutable::MONDAY)->toDateString(),
                'to' => $week->endOfWeek(CarbonImmutable::SUNDAY)->toDateString(),
                'horizon_days' => 14,
            ];
            $result = $this->registry->execute($user, $tool, $params);

            if (($result['status'] ?? 'unsupported') !== 'ok') return null;

            $result['basis'] = array_merge(
                ['Comparison re-runs the same approved tool ('.$tool.') for last week so both figures are measured.'],
                is_array($result['basis']) ? $result['basis'] : [],
            );

            return ['tool' => $tool, 'params' => $params, 'result' => $result];
        }

        $previousAnswer = trim((string) ($previous['answer'] ?? ''));
        $period = is_array($previous['period']) ? trim((string) ($previous['period']['label'] ?? '')) : '';
        $figures = is_array($previous['figures']) ? $previous['figures'] : [];

        $summary = [
            'Your previous answer came from the '.$tool.' tool'.($period !== '' ? ' for '.$period : '').'.',
            $previousAnswer !== '' ? 'It reported: '.Str::limit($previousAnswer, 600, '…') : null,
            $wantsAdvice
                ? 'Advisory next steps: confirm those figures against the underlying report, concentrate on the largest deviation it shows, and set one measurable target for the next period. This assistant cannot change a price, menu, recipe, stock level or order.'
                : 'Re-read that answer with its calculation basis before acting on it.',
        ];

        return [
            'tool' => $tool,
            'params' => [],
            'result' => [
                'status' => 'ok',
                'answer' => implode(' ', array_filter($summary)),
                'figures' => $figures,
                'period' => $previous['period'] ?? null,
                'sources' => [],
                'basis' => ['Follow-up on your previous answer; no new query was run.'],
                'assumptions' => [],
                'limitations' => ['Advisory guidance derived from the previous measured answer — not a new measurement.'],
                'warnings' => [],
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
}
