<?php

namespace App\Services\Intelligence\Culinary;

use App\Models\MenuItem;
use App\Models\RestaurantSetting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * AI Culinary Intelligence.
 *
 * The restaurant's own configured locality is the source of truth for local
 * research; when it is missing the workspace asks for it instead of guessing.
 * A configured OpenAI-compatible provider is used when present, and the
 * bundled offline reference answers when it is not — the response always says
 * which one produced the answer, and never presents generated content as an
 * approved restaurant recipe.
 */
class CulinaryIntelligenceService
{
    /** The largest cover count a reference recipe may be scaled to. */
    public const MAX_SERVINGS = 60;

    public function __construct(private readonly CulinaryKnowledgeBase $knowledge)
    {
    }

    /** @return array<string, mixed> */
    public function context(): array
    {
        $stats = $this->knowledge->stats();

        return [
            'location' => $this->location(),
            'provider' => $this->provider(),
            'cuisines' => $stats['cuisines'],
            'meal_types' => ['breakfast', 'lunch', 'dinner'],
            'occasions' => ['weekday', 'weekend', 'family', 'party', 'corporate', 'event', 'takeaway'],
            'dietary' => ['vegetarian', 'vegan', 'gluten-free', 'dairy-free'],
            'knowledge_base' => [
                'recipes' => $stats['recipes'],
                'updated_at' => $stats['updated_at'],
                'label' => 'Bundled offline culinary reference',
            ],
            'menu_grounding' => $this->menuGrounding(),
            'suggested_prompts' => $this->suggestedPrompts(),
            'capabilities' => [
                'external_research' => false,
                'external_research_note' => 'This workspace does not fetch live web pages. It uses the configured AI model and the restaurant data it is given, so current prices, stock and supplier details must be confirmed in house.',
                'menu_publishing' => false,
                'menu_publishing_note' => 'Suggestions are drafts. Nothing is written to the public menu, and an authorised manager must approve a dish before service.',
            ],
        ];
    }

    /**
     * @param  array{cuisine?: ?string, meal_type?: ?string, occasion?: ?string, dietary?: ?string, ingredient?: ?string, scope?: ?string, query?: ?string, count?: ?int}  $input
     * @return array<string, mixed>
     */
    public function recommend(array $input): array
    {
        $filters = [
            'cuisine' => $input['cuisine'] ?? null,
            'meal_type' => $input['meal_type'] ?? null,
            'occasion' => $input['occasion'] ?? null,
            'dietary' => $input['dietary'] ?? null,
            'ingredient' => $input['ingredient'] ?? null,
            'scope' => $input['scope'] ?? null,
            'query' => $input['query'] ?? null,
        ];
        $count = max(1, min((int) ($input['count'] ?? 3), 6));
        $location = $this->location();
        $provider = $this->provider();
        $notes = [];
        $limitations = [];

        if (($filters['scope'] ?? null) === 'local' && ! $location['configured']) {
            $notes[] = 'The restaurant locality is not configured yet, so local recommendations cannot be grounded in a real food environment. An administrator can set the city and country in Restaurant Settings.';
        }

        $mode = 'offline';
        $dishes = [];

        if ($provider['configured']) {
            $generated = $this->providerRecommend($filters, $count, $location);
            if ($generated !== null && $generated !== []) {
                $dishes = $generated;
                $mode = 'online';
            } else {
                $notes[] = 'The AI provider did not return a usable answer, so the offline culinary reference was used instead.';
            }
        }

        if ($dishes === []) {
            $dishes = $this->offlineRecommend($filters, $count, $location);
            if ($dishes === []) {
                $limitations[] = 'Nothing in the offline reference matches every filter. Broaden the cuisine, meal type or dietary filter.';
            }
        }

        return [
            'mode' => $mode,
            'location' => $location,
            'provider' => $provider,
            'filters' => array_filter($filters, fn ($value) => $value !== null && $value !== ''),
            'dishes' => $dishes,
            'sources' => $this->sourcesFor($mode),
            'notes' => $notes,
            'limitations' => array_merge($limitations, [
                'Quantities, timings and nutrition are working estimates for the kitchen to verify.',
                'Allergen information must be confirmed against supplier labels before a guest relies on it.',
            ]),
        ];
    }

    /**
     * @param  array{question: string, history?: list<array<string, mixed>>, dish_id?: ?string, cuisine?: ?string, meal_type?: ?string}  $input
     * @return array<string, mixed>
     */
    public function ask(array $input): array
    {
        $question = trim((string) $input['question']);
        $history = is_array($input['history'] ?? null) ? $input['history'] : [];
        $dish = $this->resolveDish($question, $input['dish_id'] ?? null, $history);
        $provider = $this->provider();
        $location = $this->location();
        $notes = [];

        if ($provider['configured']) {
            $answer = $this->providerAsk($question, $history, $dish, $location);
            if ($answer !== null) {
                return [
                    'mode' => 'online',
                    'provider' => $provider,
                    'location' => $location,
                    'question' => $question,
                    'answer' => $answer['answer'],
                    'sections' => $answer['sections'] ?? [],
                    'dishes' => $dish ? [$this->presentRecipe($dish, 'offline_knowledge_base')] : [],
                    'dish_ids' => $dish ? [(string) $dish['id']] : [],
                    'follow_ups' => $answer['follow_ups'] ?? $this->followUps($dish),
                    'sources' => $this->sourcesFor('online'),
                    'notes' => $notes,
                    'limitations' => [
                        'The answer was generated by the configured AI provider and must be verified by the kitchen.',
                        'Nutrition and allergen values are estimates, never guarantees.',
                    ],
                ];
            }
            $notes[] = 'The AI provider did not answer, so the offline culinary reference answered instead.';
        }

        $offline = $this->offlineAnswer($question, $dish, $location, $input);

        return [
            'mode' => 'offline',
            'provider' => $provider,
            'location' => $location,
            'question' => $question,
            'answer' => $offline['answer'],
            'sections' => $offline['sections'],
            'dishes' => $offline['dishes'],
            'dish_ids' => $offline['dish_ids'],
            'follow_ups' => $offline['follow_ups'],
            'sources' => $this->sourcesFor('offline'),
            'notes' => array_merge($notes, $offline['notes']),
            'limitations' => [
                'Answered from the bundled offline culinary reference and the restaurant settings; no AI provider was called.',
                'Allergen and nutrition information is an estimate for the kitchen to confirm, not a guarantee.',
            ],
        ];
    }

    /**
     * One recipe from the offline reference set, rescaled to a cover count.
     *
     * Scaling is arithmetic on the shipped reference quantities only. Units,
     * wording and any quantity without a number ("to taste") are left alone,
     * and preparation and cooking times are never scaled. The kitchen still
     * confirms yields, pan sizes and seasoning.
     *
     * @param  int|null  $servings  Requested cover count, or null for the reference count.
     * @return array<string, mixed>|null
     */
    public function recipe(string $id, ?int $servings = null): ?array
    {
        $recipe = $this->knowledge->find($id);

        if ($recipe === null) {
            return null;
        }

        $dish = $this->presentRecipe($recipe, 'offline_knowledge_base', $this->location());

        return $this->scaleDish($dish, $servings);
    }

    /**
     * Rescale a presented dish to another cover count.
     *
     * @param  array<string, mixed>  $dish
     * @return array<string, mixed>
     */
    private function scaleDish(array $dish, ?int $servings): array
    {
        $base = max(1, (int) ($dish['servings'] ?? 0));
        $requested = $servings === null ? $base : max(1, min($servings, self::MAX_SERVINGS));
        $factor = round($requested / $base, 4);

        $dish['base_servings'] = $base;
        $dish['servings'] = $requested;
        $dish['scale_factor'] = $factor;
        $dish['scaling_note'] = $requested === $base
            ? 'Quantities are the reference quantities for '.$base.' servings.'
            : 'Quantities scaled from the reference '.$base.' servings to '.$requested.' servings (×'.$this->formatQuantity($factor).'). Yields, pan sizes and seasoning still need kitchen confirmation.';

        if ($requested !== $base) {
            $dish['ingredients'] = array_map(function ($ingredient) use ($factor): array {
                $ingredient = is_array($ingredient) ? $ingredient : [];
                $reference = (string) ($ingredient['quantity'] ?? '');

                return [
                    'item' => (string) ($ingredient['item'] ?? ''),
                    'quantity' => $this->scaleQuantity($reference, $factor),
                    'reference_quantity' => $reference,
                ];
            }, (array) ($dish['ingredients'] ?? []));
        }

        return $dish;
    }

    /**
     * Multiply the numbers in a reference quantity, keeping the wording.
     *
     * Handles mixed numbers ("1 1/2"), fractions ("1/2"), ranges ("4–6") and
     * plain numbers. A quantity with no number is returned unchanged so
     * nothing is invented.
     */
    private function scaleQuantity(string $quantity, float $factor): string
    {
        if (preg_match('/\d/', $quantity) !== 1) {
            return $quantity;
        }

        // One pass only: a mixed number is scaled once as a whole, so a later
        // pass can never multiply an already-scaled figure again.
        return preg_replace_callback(
            '/(\d+)\s+(\d+)\/(\d+)|(\d+\/\d+)|(\d+(?:\.\d+)?)/',
            function (array $match) use ($factor): string {
                if (($match[1] ?? '') !== '') {
                    $value = ((float) $match[1]) + (((float) $match[2]) / (float) $match[3]);

                    return $this->formatQuantity($value * $factor);
                }

                $raw = (string) $match[0];

                if (str_contains($raw, '/')) {
                    [$numerator, $denominator] = explode('/', $raw);

                    return $this->formatQuantity(((float) $numerator) / (float) $denominator * $factor);
                }

                return $this->formatQuantity(((float) $raw) * $factor);
            },
            $quantity,
        ) ?? $quantity;
    }

    private function formatQuantity(float $value): string
    {
        if ($value <= 0) {
            return '0';
        }

        if (abs($value - round($value)) < 0.0001) {
            return (string) (int) round($value);
        }

        $text = number_format($value, $value >= 10 ? 1 : 2, '.', '');

        return rtrim(rtrim($text, '0'), '.');
    }

    // ── Location and provider ────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function location(): array
    {
        $settings = RestaurantSetting::query()->pluck('value', 'key')->all();

        $city = trim((string) ($settings['restaurant_city'] ?? ''));
        $country = trim((string) ($settings['restaurant_country'] ?? ''));
        $address = trim((string) ($settings['restaurant_address'] ?? ''));
        $configured = $city !== '' && $country !== '';

        return [
            'city' => $city !== '' ? $city : null,
            'country' => $country !== '' ? $country : null,
            'address' => $address !== '' ? $address : null,
            'latitude' => $settings['location_latitude'] ?? null,
            'longitude' => $settings['location_longitude'] ?? null,
            'configured' => $configured,
            'label' => $configured ? $city.', '.$country : null,
            'source' => 'Restaurant settings (restaurant_city, restaurant_country, restaurant_address)',
            'note' => $configured
                ? 'Recommendations are grounded in this locality.'
                : 'Set the restaurant city and country in Restaurant Settings so local research can be grounded.',
        ];
    }

    /** @return array<string, mixed> */
    private function provider(): array
    {
        $key = (string) config('services.culinary.api_key');
        $configured = trim($key) !== '';

        return [
            'mode' => $configured ? 'online' : 'offline',
            'configured' => $configured,
            'label' => $configured
                ? 'AI provider configured — answers combine the model with the offline reference'
                : 'Offline culinary reference — no AI provider is configured',
            'model' => $configured ? (string) config('services.culinary.model') : null,
            'external_research' => false,
        ];
    }

    /** Names of dishes already on the menu, so suggestions can build on them. */
    private function menuGrounding(): array
    {
        try {
            return MenuItem::query()
                ->orderBy('name')
                ->limit(12)
                ->pluck('name')
                ->map(fn ($name) => (string) $name)
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    // ── Offline recommendations and answers ──────────────────────────────────

    /** @return list<array<string, mixed>> */
    private function offlineRecommend(array $filters, int $count, array $location): array
    {
        $matches = $this->knowledge->search($filters, $count);

        // A local request with no configured locality still returns the local
        // reference, clearly marked, rather than an empty screen.
        if ($matches === [] && ($filters['scope'] ?? null) === 'local') {
            $matches = $this->knowledge->search(['scope' => 'local'], $count);
        }

        return array_map(
            fn (array $recipe) => $this->presentRecipe($recipe, 'offline_knowledge_base', $location),
            $matches,
        );
    }

    /**
     * @return array{answer: string, sections: list<array<string, mixed>>, dishes: list<array<string, mixed>>, dish_ids: list<string>, follow_ups: list<string>, notes: list<string>}
     */
    private function offlineAnswer(string $question, ?array $dish, array $location, array $input): array
    {
        $needle = mb_strtolower($question);
        $notes = [];

        if ($dish !== null) {
            $recipe = $this->presentRecipe($dish, 'offline_knowledge_base', $location);

            if ($this->mentions($needle, ['substitut', 'alternative', 'replace', 'instead of', 'cheaper'])) {
                return $this->answerSubstitutions($recipe);
            }

            if ($this->mentions($needle, ['allerg', 'gluten', 'dairy', 'nut', 'safe to eat', 'vegan', 'vegetarian'])) {
                return $this->answerDietary($recipe);
            }

            if ($this->mentions($needle, ['storage', 'store', 'keep', 'fridge', 'freeze', 'shelf life'])) {
                return $this->answerStorage($recipe);
            }

            if ($this->mentions($needle, ['plate', 'present', 'garnish', 'serve with'])) {
                return $this->answerPlating($recipe);
            }

            if ($this->mentions($needle, ['equipment', 'tool', 'pan', 'oven', 'what do i need'])) {
                return $this->answerEquipment($recipe);
            }

            if ($this->mentions($needle, ['calorie', 'nutrition', 'protein', 'carb', 'fat content'])) {
                return $this->answerNutrition($recipe);
            }

            return $this->answerRecipe($recipe);
        }

        // No dish in context: treat the question as a request for suggestions.
        $filters = [
            'query' => null,
            'cuisine' => $input['cuisine'] ?? null,
            'meal_type' => $input['meal_type'] ?? null,
        ];

        $matches = $this->knowledge->search($filters, 4);
        if ($matches === [] || $this->mentions($needle, ['recommend', 'suggest', 'menu', 'idea', 'plan', 'what should'])) {
            $matches = $matches !== [] ? $matches : $this->knowledge->search(['scope' => 'local'], 4);
        }

        if ($matches === []) {
            return [
                'answer' => "I could not find that in the offline culinary reference.\n\nAsk about a dish in the reference, or broaden the cuisine, meal type or dietary filter. With an AI provider configured, open-ended questions get a wider answer.",
                'sections' => [],
                'dishes' => [],
                'dish_ids' => [],
                'follow_ups' => $this->suggestedPrompts(),
                'notes' => ['No AI provider is configured, so only the bundled reference can answer.'],
            ];
        }

        $dishes = array_map(fn (array $recipe) => $this->presentRecipe($recipe, 'offline_knowledge_base', $location), $matches);
        $lines = ["From the offline culinary reference, these fit what you asked for:"];

        foreach ($dishes as $index => $entry) {
            $lines[] = ($index + 1).'. '.$entry['name'].' — '.$entry['cuisine'].', '.$entry['total_minutes'].' minutes, serves '.$entry['servings'].'.';
        }

        $lines[] = 'Ask about any of these by name for the full recipe, substitutions, allergens or storage.';

        return [
            'answer' => implode("\n", $lines),
            'sections' => [],
            'dishes' => $dishes,
            'dish_ids' => array_map(fn (array $entry) => (string) $entry['id'], $dishes),
            'follow_ups' => $this->followUps($dishes[0] ?? null, $dishes),
            'notes' => $notes,
        ];
    }

    /** @return array<string, mixed> */
    private function answerRecipe(array $recipe): array
    {
        $sections = [
            ['heading' => 'Ingredients', 'items' => array_map(
                fn ($item) => is_array($item) ? ($item['item'].' — '.$item['quantity']) : (string) $item,
                $recipe['ingredients'],
            )],
            ['heading' => 'Method', 'items' => array_map('strval', $recipe['steps'])],
            ['heading' => 'Equipment', 'items' => array_map('strval', $recipe['equipment'])],
            ['heading' => 'Serving and plating', 'items' => array_merge(
                [(string) $recipe['plating']],
                array_map(fn ($item) => 'Serve with: '.$item, $recipe['accompaniments']),
            )],
        ];

        return [
            'answer' => $recipe['name']."\n\n".$recipe['description']."\n\nPreparation ".$recipe['prep_minutes'].' minutes, cooking '.$recipe['cook_minutes'].' minutes, serves '.$recipe['servings'].'.',
            'sections' => $sections,
            'dishes' => [$recipe],
            'dish_ids' => [(string) $recipe['id']],
            'follow_ups' => $this->followUps($recipe),
            'notes' => [$recipe['approval'], $recipe['verification']],
        ];
    }

    /** @return array<string, mixed> */
    private function answerSubstitutions(array $recipe): array
    {
        $items = [];
        foreach ($recipe['substitutions'] as $entry) {
            $items[] = $entry['ingredient'].' → '.implode(', ', $entry['alternatives']).'. '.$entry['note'];
        }

        return [
            'answer' => 'Substitutions for '.$recipe['name'].'. Confirm any change with the kitchen before service, because an alternative can change the allergen profile and the cost per portion.',
            'sections' => [['heading' => 'Substitutions', 'items' => $items]],
            'dishes' => [$recipe],
            'dish_ids' => [(string) $recipe['id']],
            'follow_ups' => ['What allergens does '.$recipe['name'].' contain?', 'How should '.$recipe['name'].' be stored?', 'Suggest a cheaper version of '.$recipe['name']],
            'notes' => [$recipe['allergen_note']],
        ];
    }

    /** @return array<string, mixed> */
    private function answerDietary(array $recipe): array
    {
        return [
            'answer' => 'Dietary and allergen position for '.$recipe['name'].'. Treat this as guidance only: the kitchen must confirm supplier labels and cross-contamination controls before serving a guest with a serious allergy.',
            'sections' => [
                ['heading' => 'Suitable for', 'items' => $recipe['dietary'] === [] ? ['No declared dietary suitability'] : $recipe['dietary']],
                ['heading' => 'Declared allergens', 'items' => $recipe['allergens'] === [] ? ['No major allergen in the base recipe'] : $recipe['allergens']],
                ['heading' => 'Kitchen note', 'items' => [$recipe['allergen_note']]],
            ],
            'dishes' => [$recipe],
            'dish_ids' => [(string) $recipe['id']],
            'follow_ups' => ['What can replace the main allergen?', 'Give me the full recipe for '.$recipe['name'], 'Suggest a vegetarian alternative'],
            'notes' => ['Allergen statements must be confirmed with the restaurant; an AI or reference answer is never a guarantee.'],
        ];
    }

    /** @return array<string, mixed> */
    private function answerStorage(array $recipe): array
    {
        return [
            'answer' => 'Storage guidance for '.$recipe['name'].'.',
            'sections' => [['heading' => 'Storage', 'items' => [(string) $recipe['storage']]]],
            'dishes' => [$recipe],
            'dish_ids' => [(string) $recipe['id']],
            'follow_ups' => ['Can I prepare '.$recipe['name'].' in advance?', 'What are the ingredients for '.$recipe['name'].'?'],
            'notes' => ['Confirm holding and reheating limits against your food-safety policy; this reference does not replace it.'],
        ];
    }

    /** @return array<string, mixed> */
    private function answerPlating(array $recipe): array
    {
        return [
            'answer' => 'Presentation for '.$recipe['name'].'.',
            'sections' => [
                ['heading' => 'Plating', 'items' => [(string) $recipe['plating']]],
                ['heading' => 'Accompaniments', 'items' => array_map('strval', $recipe['accompaniments'])],
            ],
            'dishes' => [$recipe],
            'dish_ids' => [(string) $recipe['id']],
            'follow_ups' => ['Give me the full recipe for '.$recipe['name'], 'Suggest a menu category for '.$recipe['name']],
            'notes' => [],
        ];
    }

    /** @return array<string, mixed> */
    private function answerEquipment(array $recipe): array
    {
        return [
            'answer' => 'Equipment needed for '.$recipe['name'].'.',
            'sections' => [['heading' => 'Equipment', 'items' => array_map('strval', $recipe['equipment'])]],
            'dishes' => [$recipe],
            'dish_ids' => [(string) $recipe['id']],
            'follow_ups' => ['How long does '.$recipe['name'].' take?', 'Give me the full recipe for '.$recipe['name']],
            'notes' => [],
        ];
    }

    /** @return array<string, mixed> */
    private function answerNutrition(array $recipe): array
    {
        $nutrition = $recipe['nutrition'];

        return [
            'answer' => 'Estimated nutrition for '.$recipe['name'].'. These are estimates, not laboratory figures, and the kitchen must verify them with its own portion weights before publishing.',
            'sections' => [['heading' => 'Estimated per serving', 'items' => array_map(
                fn ($key, $value) => Str::headline((string) $key).': '.$value,
                array_keys($nutrition['per_serving'] ?? []),
                array_values($nutrition['per_serving'] ?? []),
            )]],
            'dishes' => [$recipe],
            'dish_ids' => [(string) $recipe['id']],
            'follow_ups' => ['What allergens does '.$recipe['name'].' contain?', 'Suggest a lighter version of '.$recipe['name']],
            'notes' => [(string) ($nutrition['note'] ?? 'Estimates only.')],
        ];
    }

    // ── Provider calls ───────────────────────────────────────────────────────

    /** @return list<array<string, mixed>>|null */
    private function providerRecommend(array $filters, int $count, array $location): ?array
    {
        $schema = '{"dishes":[{"name":"","cuisine":"","description":"","servings":4,"prep_minutes":0,"cook_minutes":0,"equipment":[""],"ingredients":[{"item":"","quantity":""}],"steps":[""],"method":"","plating":"","accompaniments":[""],"storage":"","allergens":[""],"allergen_note":"","nutrition":{"per_serving":{"calories":"","protein":"","carbohydrate":"","fat":""}},"menu_category":"","variations":[""]}]}';

        $prompt = "Recommend {$count} restaurant dishes. "
            .'Filters: cuisine='.($filters['cuisine'] ?: 'any').', meal='.($filters['meal_type'] ?: 'any')
            .', occasion='.($filters['occasion'] ?: 'any').', dietary='.($filters['dietary'] ?: 'any')
            .', ingredient='.($filters['ingredient'] ?: 'any').', scope='.($filters['scope'] ?: 'any').'. '
            .'Restaurant locality: '.($location['label'] ?? 'not configured').'. '
            .'Dishes already on the menu: '.implode(', ', array_slice($this->menuGrounding(), 0, 8)).'. '
            .'Return JSON only, matching this shape: '.$schema
            .' Use metric quantities. Mark nutrition as estimates. Do not invent a source URL.';

        $payload = $this->chat([
            ['role' => 'system', 'content' => 'You are a culinary research assistant for a professional restaurant kitchen. You give practical, accurate guidance and you never invent certifications, sources or allergen guarantees.'],
            ['role' => 'user', 'content' => $prompt],
        ]);

        if ($payload === null) {
            return null;
        }

        $dishes = is_array($payload['dishes'] ?? null) ? $payload['dishes'] : [];
        $normalised = [];

        foreach ($dishes as $dish) {
            if (! is_array($dish) || empty($dish['name'])) continue;
            $normalised[] = $this->presentGeneratedDish($dish, $location);
        }

        return $normalised === [] ? null : $normalised;
    }

    /** @return array{answer: string, sections?: list<array<string, mixed>>, follow_ups?: list<string>}|null */
    private function providerAsk(string $question, array $history, ?array $dish, array $location): ?array
    {
        $messages = [[
            'role' => 'system',
            'content' => 'You are the culinary assistant inside a restaurant operations suite. Answer for professional cooks. Be concrete and organised, use short headings, and never guarantee allergens, storage times or nutrition. Restaurant locality: '
                .($location['label'] ?? 'not configured')
                .'. Dishes on the menu: '.implode(', ', array_slice($this->menuGrounding(), 0, 8))
                .'. Return JSON only: {"answer":"","sections":[{"heading":"","items":[""]}],"follow_ups":[""]}.',
        ]];

        foreach (array_slice($history, -6) as $turn) {
            $role = ($turn['role'] ?? '') === 'assistant' ? 'assistant' : 'user';
            $content = trim((string) ($turn['content'] ?? ''));
            if ($content !== '') {
                $messages[] = ['role' => $role, 'content' => Str::limit($content, 800, '')];
            }
        }

        if ($dish !== null) {
            $messages[] = ['role' => 'system', 'content' => 'Reference recipe in context: '.json_encode($this->presentRecipe($dish, 'offline_knowledge_base'), JSON_UNESCAPED_SLASHES)];
        }

        $messages[] = ['role' => 'user', 'content' => $question];

        $payload = $this->chat($messages);

        if ($payload === null || ! is_string($payload['answer'] ?? null)) {
            return null;
        }

        return [
            'answer' => (string) $payload['answer'],
            'sections' => is_array($payload['sections'] ?? null) ? $payload['sections'] : [],
            'follow_ups' => is_array($payload['follow_ups'] ?? null) ? array_values(array_map('strval', $payload['follow_ups'])) : [],
        ];
    }

    /** @return array<string, mixed>|null */
    private function chat(array $messages): ?array
    {
        $key = (string) config('services.culinary.api_key');
        if (trim($key) === '') {
            return null;
        }

        try {
            $response = Http::withToken($key)
                ->acceptJson()
                ->timeout((int) config('services.culinary.timeout', 30))
                ->post(rtrim((string) config('services.culinary.base_url'), '/').'/chat/completions', [
                    'model' => (string) config('services.culinary.model'),
                    'messages' => $messages,
                    'temperature' => 0.4,
                    'response_format' => ['type' => 'json_object'],
                ]);

            if (! $response->successful()) {
                report(new \RuntimeException('Culinary provider returned HTTP '.$response->status()));

                return null;
            }

            $content = (string) ($response->json('choices.0.message.content') ?? '');
            $content = trim(preg_replace('/^```(?:json)?|```$/m', '', $content) ?? '');
            $decoded = json_decode($content, true);

            return is_array($decoded) ? $decoded : null;
        } catch (\Throwable $exception) {
            report($exception);

            return null;
        }
    }

    // ── Presentation ─────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function presentRecipe(array $recipe, string $origin, array $location = []): array
    {
        $prep = (int) ($recipe['prep_minutes'] ?? 0);
        $cook = (int) ($recipe['cook_minutes'] ?? 0);

        return [
            'id' => (string) ($recipe['id'] ?? ''),
            'name' => (string) ($recipe['name'] ?? ''),
            'cuisine' => (string) ($recipe['cuisine'] ?? ''),
            'region' => (string) ($recipe['region'] ?? ''),
            'local' => (bool) ($recipe['local'] ?? false),
            'description' => (string) ($recipe['description'] ?? ''),
            'servings' => (int) ($recipe['servings'] ?? 0),
            'prep_minutes' => $prep,
            'cook_minutes' => $cook,
            'total_minutes' => $prep + $cook,
            'equipment' => array_values(array_map('strval', $recipe['equipment'] ?? [])),
            'ingredients' => array_values($recipe['ingredients'] ?? []),
            'steps' => array_values(array_map('strval', $recipe['steps'] ?? [])),
            'method' => (string) ($recipe['method'] ?? ''),
            'plating' => (string) ($recipe['plating'] ?? ''),
            'accompaniments' => array_values(array_map('strval', $recipe['accompaniments'] ?? [])),
            'storage' => (string) ($recipe['storage'] ?? ''),
            'allergens' => array_values(array_map('strval', $recipe['allergens'] ?? [])),
            'allergen_note' => (string) ($recipe['allergen_note'] ?? ''),
            'nutrition' => $recipe['nutrition'] ?? null,
            'menu_category' => (string) ($recipe['menu_category'] ?? ''),
            'variations' => array_values(array_map('strval', $recipe['variations'] ?? [])),
            'substitutions' => array_values($recipe['substitutions'] ?? []),
            'dietary' => array_values(array_map('strval', $recipe['dietary'] ?? [])),
            'meal_types' => array_values(array_map('strval', $recipe['meal_types'] ?? [])),
            'occasions' => array_values(array_map('strval', $recipe['occasions'] ?? [])),
            'keywords' => array_values(array_map('strval', $recipe['keywords'] ?? [])),
            'origin' => $origin,
            'verified' => false,
            'approval' => 'Draft suggestion — an authorised manager must approve it before it reaches a menu or a guest.',
            'verification' => (string) ($recipe['verification'] ?? 'Kitchen verification required.'),
            'locality' => $location['label'] ?? null,
            'sources' => $recipe['sources'] ?? [['type' => 'internal_knowledge_base', 'label' => 'Special Delicacies offline culinary reference']],
        ];
    }

    /** @return array<string, mixed> */
    private function presentGeneratedDish(array $dish, array $location): array
    {
        $nutrition = is_array($dish['nutrition'] ?? null) ? $dish['nutrition'] : null;

        return [
            'id' => 'ai-'.substr(sha1((string) ($dish['name'] ?? '').($location['label'] ?? '')), 0, 12),
            'name' => (string) ($dish['name'] ?? ''),
            'cuisine' => (string) ($dish['cuisine'] ?? ''),
            'region' => '',
            'local' => false,
            'description' => (string) ($dish['description'] ?? ''),
            'servings' => (int) ($dish['servings'] ?? 0),
            'prep_minutes' => (int) ($dish['prep_minutes'] ?? 0),
            'cook_minutes' => (int) ($dish['cook_minutes'] ?? 0),
            'total_minutes' => (int) ($dish['prep_minutes'] ?? 0) + (int) ($dish['cook_minutes'] ?? 0),
            'equipment' => array_values(array_map('strval', (array) ($dish['equipment'] ?? []))),
            'ingredients' => array_values((array) ($dish['ingredients'] ?? [])),
            'steps' => array_values(array_map('strval', (array) ($dish['steps'] ?? []))),
            'method' => (string) ($dish['method'] ?? ''),
            'plating' => (string) ($dish['plating'] ?? ''),
            'accompaniments' => array_values(array_map('strval', (array) ($dish['accompaniments'] ?? []))),
            'storage' => (string) ($dish['storage'] ?? ''),
            'allergens' => array_values(array_map('strval', (array) ($dish['allergens'] ?? []))),
            'allergen_note' => (string) ($dish['allergen_note'] ?? 'Confirm allergens with the kitchen before serving.'),
            'nutrition' => $nutrition,
            'menu_category' => (string) ($dish['menu_category'] ?? ''),
            'variations' => array_values(array_map('strval', (array) ($dish['variations'] ?? []))),
            'substitutions' => [],
            'dietary' => [],
            'meal_types' => [],
            'occasions' => [],
            'keywords' => [],
            'origin' => 'ai_generated',
            'verified' => false,
            'approval' => 'AI-generated draft — an authorised manager must approve it before it reaches a menu or a guest.',
            'verification' => 'Verify quantities, allergens and food-safety steps before service.',
            'locality' => $location['label'] ?? null,
            'sources' => [['type' => 'ai_model', 'label' => 'Generated by the configured AI provider — not a verified culinary source']],
        ];
    }

    /** @return list<array<string, string>> */
    private function sourcesFor(string $mode): array
    {
        if ($mode === 'online') {
            return [
                ['type' => 'restaurant_settings', 'label' => 'Restaurant locality from Restaurant Settings'],
                ['type' => 'ai_model', 'label' => 'Configured AI provider — generated, not a verified source'],
            ];
        }

        return [
            ['type' => 'restaurant_settings', 'label' => 'Restaurant locality from Restaurant Settings'],
            ['type' => 'internal_knowledge_base', 'label' => 'Special Delicacies offline culinary reference'],
        ];
    }

    private function resolveDish(string $question, ?string $dishId, array $history): ?array
    {
        if (is_string($dishId) && $dishId !== '') {
            $found = $this->knowledge->find($dishId);
            if ($found !== null) {
                return $found;
            }
        }

        $needle = mb_strtolower($question);

        // "the second dish", "dish 2" → pick from the most recent suggestion list.
        if (preg_match('/\b(first|second|third|fourth|1st|2nd|3rd|4th|dish\s*[1-4])\b/', $needle, $match) === 1) {
            $index = match ($match[1]) {
                'first', '1st', 'dish 1' => 0,
                'second', '2nd', 'dish 2' => 1,
                'third', '3rd', 'dish 3' => 2,
                default => 3,
            };

            foreach (array_reverse($history) as $turn) {
                $ids = array_values(array_filter((array) ($turn['dish_ids'] ?? []), 'is_string'));
                if ($ids !== [] && isset($ids[$index])) {
                    $found = $this->knowledge->find($ids[$index]);
                    if ($found !== null) {
                        return $found;
                    }
                }
            }
        }

        foreach (array_reverse($history) as $turn) {
            $ids = array_values(array_filter((array) ($turn['dish_ids'] ?? []), 'is_string'));
            if ($ids !== [] && ($this->mentions($needle, ['that dish', 'this dish', 'it', 'same dish', 'that recipe']))) {
                $found = $this->knowledge->find($ids[0]);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return $this->knowledge->matchByName($question);
    }

    private function mentions(string $needle, array $terms): bool
    {
        foreach ($terms as $term) {
            if (str_contains($needle, $term)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function followUps(?array $recipe, array $dishes = []): array
    {
        if ($recipe === null) {
            return $this->suggestedPrompts();
        }

        $name = (string) $recipe['name'];

        return array_values(array_filter([
            'Give me the full recipe for '.$name,
            'What can I substitute in '.$name.'?',
            'What allergens does '.$name.' contain?',
            'How should '.$name.' be stored?',
            count($dishes) > 1 ? 'Suggest a dessert to follow '.$name : null,
        ]));
    }

    /** @return list<string> */
    private function suggestedPrompts(): array
    {
        return [
            'Suggest a Ghanaian lunch menu for a corporate client',
            'Give me three Chinese dishes we could add to the menu',
            'What Italian main courses suit a set dinner?',
            'Plan a vegetarian dinner menu with local ingredients',
            'Which of our current dishes could be adapted for a cheaper lunch?',
        ];
    }
}
