<?php

namespace App\Services\Intelligence\Culinary;

use App\Models\IntelligenceAssistantExchange;
use App\Models\MenuItem;
use App\Models\RestaurantSetting;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Support\Str;

/**
 * AI Culinary Intelligence — location-aware menu research and recipes.
 *
 * The workspace is deterministic and fully local: it answers from the curated
 * knowledge base in config/culinary.php, grounded with the restaurant's own
 * menu and its configured location. No question, ingredient or customer detail
 * is sent to an external service, and nothing here can publish a menu or edit a
 * recipe — suggestions always wait for authorised staff review.
 */
class CulinaryIntelligenceService
{
    public function __construct(private readonly AuditService $audit) {}

    /**
     * The workspace context: where the restaurant is, what it can research and
     * which filters are available.
     *
     * @return array<string, mixed>
     */
    public function context(): array
    {
        $location = $this->location();
        $dishes = $this->dishes();

        $cuisines = array_map(function (array $cuisine) use ($location, $dishes): array {
            $count = count(array_filter($dishes, fn (array $dish): bool => $dish['cuisine'] === $cuisine['slug']));

            return $cuisine + [
                'local' => $this->isLocalCuisine($cuisine, $location),
                'dishes' => $count,
            ];
        }, config('culinary.cuisines', []));

        return [
            'generated_at' => now()->toIso8601String(),
            'location' => $location,
            'cuisines' => $cuisines,
            'meal_types' => config('culinary.meal_types', []),
            'occasions' => config('culinary.occasions', []),
            'dietary' => config('culinary.dietary', []),
            'provider' => $this->provider(),
            'knowledge_base' => [
                'dishes' => count($dishes),
                'cuisines' => count($cuisines),
                'source' => 'Shipped culinary reference set (config/culinary.php)',
                'editable' => false,
            ],
            'menu_grounding' => $this->menuSnapshot(),
            'notes' => [
                'Recommendations are advisory. Nothing is published to the public menu until an authorised manager approves it.',
                'Ingredient quantities, nutrition and allergen details are house references and estimates; the kitchen must confirm them before service.',
                'No external provider is enabled, so no question or ingredient leaves this application.',
            ],
        ];
    }

    /**
     * Filter and rank the knowledge base, grounded with the restaurant's menu.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function recommendations(array $filters): array
    {
        $location = $this->location();
        $query = trim((string) ($filters['query'] ?? ''));
        $cuisine = $this->nullableString($filters['cuisine'] ?? null);
        $mealType = $this->nullableString($filters['meal_type'] ?? null);
        $occasion = $this->nullableString($filters['occasion'] ?? null);
        $dietary = $this->nullableString($filters['dietary'] ?? null);
        $localOnly = filter_var($filters['local_only'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $limit = min((int) config('culinary.limits.max_results', 12), max(1, (int) ($filters['limit'] ?? 12)));

        $menu = $this->menuSnapshot();
        $menuNames = array_map(fn (array $item): string => $this->normalise($item['name']), $menu['items']);

        $scored = [];
        foreach ($this->dishes() as $dish) {
            $cuisineMeta = $this->cuisineMeta($dish['cuisine']);
            $isLocal = $this->isLocalCuisine($cuisineMeta, $location);

            if ($cuisine !== null && $dish['cuisine'] !== $cuisine) continue;
            if ($localOnly && ! $isLocal) continue;
            if ($mealType !== null && ! in_array($mealType, $dish['meal_types'], true)) continue;
            if ($occasion !== null && ! in_array($occasion, $dish['occasions'], true)) continue;
            if ($dietary !== null && ! in_array($dietary, $dish['dietary'], true)) continue;

            $score = 0;
            $haystack = $this->normalise($dish['name'].' '.$dish['description'].' '.implode(' ', array_column($dish['ingredients'], 'item')));

            if ($query !== '') {
                $tokens = array_values(array_filter(preg_split('/\s+/', $this->normalise($query)) ?: []));
                $matches = 0;
                foreach ($tokens as $token) {
                    if (strlen($token) >= 3 && str_contains($haystack, $token)) $matches++;
                }
                if ($matches === 0) continue;
                $score += $matches * 4;
            }

            if ($isLocal) $score += 3;
            if ($query === '' && $mealType !== null && in_array($mealType, $dish['meal_types'], true)) $score += 1;
            if (in_array($this->normalise($dish['name']), $menuNames, true)) $score += 2;

            $scored[] = ['dish' => $dish, 'score' => $score, 'local' => $isLocal, 'on_menu' => in_array($this->normalise($dish['name']), $menuNames, true)];
        }

        usort($scored, fn (array $a, array $b): int => $b['score'] <=> $a['score'] ?: strcmp($a['dish']['name'], $b['dish']['name']));

        $selected = array_slice($scored, 0, $limit);

        return [
            'generated_at' => now()->toIso8601String(),
            'location' => $location,
            'filters' => [
                'query' => $query,
                'cuisine' => $cuisine,
                'meal_type' => $mealType,
                'occasion' => $occasion,
                'dietary' => $dietary,
                'local_only' => $localOnly,
            ],
            'dishes' => array_map(fn (array $row): array => $this->summarise($row['dish'], $row['local'], $row['on_menu']), $selected),
            'menu_grounding' => [
                'menu_items_considered' => count($menu['items']),
                'on_menu_matches' => count(array_filter($selected, fn (array $row): bool => $row['on_menu'])),
                'note' => $menu['note'],
            ],
            'provider' => $this->provider(),
            'basis' => [
                'Curated culinary reference set shipped with the application.',
                'Restaurant menu items and categories from the existing menu module (read only).',
                $location['configured']
                    ? 'Configured restaurant location: '.$location['label'].'.'
                    : 'No restaurant location is configured, so local recommendations are unavailable.',
            ],
            'limitations' => $this->limitations($location),
            'sources' => [
                ['type' => 'local_knowledge_base', 'description' => 'Shipped culinary reference set (config/culinary.php).'],
                ['type' => 'restaurant_menu', 'description' => 'Existing menu items, read only; used to show what is already on the menu.'],
            ],
        ];
    }

    /**
     * One recipe from the reference set.
     *
     * `servings` rescales the reference quantities to the requested cover count.
     * Scaling is arithmetic on the shipped numbers only — the kitchen still
     * confirms yields, pan sizes and seasoning.
     *
     * @param  int|null  $servings  Requested cover count, or null for the reference count.
     * @return array<string, mixed>|null
     */
    public function recipe(string $slug, ?int $servings = null): ?array
    {
        $dish = $this->findDishBySlug($slug);

        if ($dish === null) return null;

        $location = $this->location();
        $menu = $this->menuSnapshot();
        $onMenu = in_array($this->normalise($dish['name']), array_map(fn (array $item): string => $this->normalise($item['name']), $menu['items']), true);
        $baseServings = max(1, (int) ($dish['servings'] ?? 1));
        $requested = $servings !== null ? max(1, min($servings, 60)) : $baseServings;
        $factor = round($requested / $baseServings, 4);
        $detail = $this->detail($dish);

        if ($requested !== $baseServings) {
            $detail['ingredients'] = $this->scaleIngredients($dish, $factor);
        }

        return array_merge($this->summarise($dish, $this->isLocalCuisine($this->cuisineMeta($dish['cuisine']), $location), $onMenu), [
            'servings' => $requested,
            'base_servings' => $baseServings,
            'scale_factor' => $factor,
            'scaling_note' => $requested === $baseServings
                ? 'Quantities are the reference quantities for '.$baseServings.' servings.'
                : 'Quantities scaled from the reference '.$baseServings.' servings to '.$requested
                    .' servings (×'.$this->formatQuantity($factor).'). Yields, pan sizes and seasoning still need kitchen confirmation.',
            'full' => $detail,
        ]);
    }

    /**
     * Answer a culinary question, resolving follow-ups against the dishes the
     * conversation already discussed.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function ask(User $user, array $input): array
    {
        $started = microtime(true);
        $question = Str::limit(trim((string) ($input['question'] ?? '')), (int) config('culinary.limits.max_question_length', 600), '');
        $history = is_array($input['history'] ?? null) ? array_slice($input['history'], -1 * (int) config('culinary.limits.max_history_turns', 8)) : [];
        $contextDishes = $this->contextDishes($input['context']['dishes'] ?? []);
        $location = $this->location();
        $provider = $this->provider();

        if ($question === '') {
            return $this->record($user, $question, 'unsupported', [
                'summary' => 'Ask a question about a menu, a recipe or a dish to get started.',
                'sections' => [],
                'follow_ups' => $this->suggestedQuestions(),
            ], $provider, $started, []);
        }

        $lower = mb_strtolower($question);
        $intent = $this->intent($lower);
        $answer = match ($intent) {
            'recipe' => $this->recipeAnswer($question, $lower, $contextDishes),
            'substitution' => $this->substitutionAnswer($question, $lower, $contextDishes),
            'allergen' => $this->allergenAnswer($question, $lower, $contextDishes),
            'safety' => $this->safetyAnswer(),
            'menu' => $this->menuAnswer($question, $lower, $location),
            default => $this->menuAnswer($question, $lower, $location),
        };

        $status = $answer['status'] ?? 'answered';
        unset($answer['status']);

        return $this->record($user, $question, $status, $answer, $provider, $started, [
            'intent' => $intent,
            'dishes' => array_map(fn (array $dish): string => $dish['slug'], $contextDishes),
        ]);
    }

    /**
     * Answer a culinary question without recording an exchange.
     *
     * Used by the management assistant's culinary tools, so one question is
     * recorded once by the assistant itself.
     *
     * @return array<string, mixed>
     */
    public function research(string $question): array
    {
        $lower = mb_strtolower($question);

        return match ($this->intent($lower)) {
            'recipe' => $this->recipeAnswer($question, $lower, []),
            'substitution' => $this->substitutionAnswer($question, $lower, []),
            'allergen' => $this->allergenAnswer($question, $lower, []),
            'safety' => $this->safetyAnswer(),
            default => $this->menuAnswer($question, $lower, $this->location()),
        };
    }

    /* --------------------------------------------------------------------- */
    /* Answers                                                               */
    /* --------------------------------------------------------------------- */

    /**
     * @param  list<array<string, mixed>>  $contextDishes
     * @return array<string, mixed>
     */
    private function recipeAnswer(string $question, string $lower, array $contextDishes): array
    {
        $dish = $this->resolveDish($lower, $contextDishes);

        if ($dish === null) {
            return [
                'status' => 'not_found',
                'summary' => 'I could not tell which dish you mean. Name the dish, or ask for menu ideas first so I can refer back to them.',
                'sections' => [],
                'follow_ups' => ['Show me Ghanaian lunch menu ideas', 'Give me a recipe for jollof rice'],
            ];
        }

        $detail = $this->detail($dish);

        return [
            'status' => 'answered',
            'summary' => $dish['name'].' — '.$dish['servings'].' servings, '.($dish['prep_minutes'] + $dish['cook_minutes']).' minutes total.',
            'dish' => $this->summarise($dish, false, false),
            'sections' => [
                [
                    'heading' => 'Ingredients',
                    'ingredients' => $detail['ingredients'],
                ],
                [
                    'heading' => 'Method',
                    'steps' => $detail['steps'],
                ],
                [
                    'heading' => 'Equipment',
                    'lines' => $detail['equipment'],
                ],
                [
                    'heading' => 'Plating and accompaniments',
                    'body' => $detail['plating'],
                    'lines' => $detail['accompaniments'],
                ],
                [
                    'heading' => 'Storage',
                    'body' => $detail['storage'],
                ],
                [
                    'heading' => 'Allergens (confirm before service)',
                    'body' => $detail['allergens'] === []
                        ? 'No declared allergens in this reference, but ingredients and cross-contamination must be confirmed by the kitchen.'
                        : 'Declared reference allergens: '.implode(', ', $detail['allergens']).'. Confirm with suppliers and the kitchen before service.',
                ],
            ],
            'follow_ups' => ['Suggest a cheaper alternative for one of the ingredients', 'What can I serve with '.$dish['name'].'?', 'Show me a similar '.$this->cuisineMeta($dish['cuisine'])['label'].' dish'],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $contextDishes
     * @return array<string, mixed>
     */
    private function substitutionAnswer(string $question, string $lower, array $contextDishes): array
    {
        $dish = $this->resolveDish($lower, $contextDishes);

        if ($dish === null) {
            return [
                'status' => 'not_found',
                'summary' => 'Tell me which recipe the substitution is for, for example “a cheaper alternative in the groundnut soup”.',
                'sections' => [],
                'follow_ups' => ['Give me a recipe for groundnut soup', 'Which ingredients can I substitute in jollof rice?'],
            ];
        }

        $cheaper = str_contains($lower, 'cheap') || str_contains($lower, 'cost') || str_contains($lower, 'budget');
        $substitutions = $this->substitutions($dish, $cheaper);

        return [
            'status' => 'answered',
            'summary' => 'Substitution guidance for '.$dish['name'].($cheaper ? ', prioritising cheaper options.' : '.'),
            'dish' => $this->summarise($dish, false, false),
            'sections' => [
                [
                    'heading' => 'Possible substitutions',
                    'lines' => array_map(
                        fn (array $row): string => $row['ingredient'].' → '.implode(' or ', $row['alternatives']).'. '.$row['note'],
                        $substitutions,
                    ),
                ],
                [
                    'heading' => 'Before you change the recipe',
                    'lines' => [
                        'Check the supplier has the alternative in stock and at what price.',
                        'Re-check allergens: a substitution can introduce a new allergen (for example nut pastes or dairy).',
                        'Taste and adjust seasoning; some alternatives change the colour and sweetness of the dish.',
                    ],
                ],
            ],
            'follow_ups' => ['Show the full recipe for '.$dish['name'], 'What is a cheaper protein option?'],
            'limitations' => ['Substitutions are general culinary guidance, not an approved recipe change. Update the recipe only after kitchen review.'],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $contextDishes
     * @return array<string, mixed>
     */
    private function allergenAnswer(string $question, string $lower, array $contextDishes): array
    {
        $dish = $this->resolveDish($lower, $contextDishes);

        if ($dish === null) {
            return [
                'status' => 'not_found',
                'summary' => 'Name the dish whose allergens you want to check.',
                'sections' => [],
                'follow_ups' => ['What are the allergens in mapo tofu?'],
            ];
        }

        return [
            'status' => 'answered',
            'summary' => $dish['name'].': '.($dish['allergens'] === [] ? 'no allergens declared in the reference.' : 'declared reference allergens: '.implode(', ', $dish['allergens']).'.'),
            'dish' => $this->summarise($dish, false, false),
            'sections' => [
                [
                    'heading' => 'What this means',
                    'lines' => [
                        'This is the reference allergen list for the dish, not a guarantee for your kitchen.',
                        'Confirm every ingredient label with the supplier and check cross-contamination in preparation and frying.',
                        'For a serious allergy, a manager must confirm suitability before the dish is served.',
                    ],
                ],
            ],
            'follow_ups' => ['Show the full recipe for '.$dish['name'], 'Suggest a nut-free alternative'],
            'limitations' => ['Allergen information must be confirmed by the restaurant; it is never guaranteed by the assistant.'],
        ];
    }

    /** @return array<string, mixed> */
    private function safetyAnswer(): array
    {
        return [
            'status' => 'answered',
            'summary' => 'Food-safety limits are not something I will estimate. Use your verified kitchen food-safety standard.',
            'sections' => [
                [
                    'heading' => 'How to answer this safely',
                    'lines' => [
                        'Check the current guidance issued by your local food-safety authority for storage times and cooking temperatures.',
                        'Use a calibrated probe thermometer for meat, poultry and reheated dishes, and record the reading.',
                        'When in doubt, discard the food. Do not rely on an AI suggestion for a food-safety decision.',
                    ],
                ],
            ],
            'follow_ups' => ['Show the storage guidance for banku with grilled tilapia', 'Give me a recipe for red-red'],
            'limitations' => ['Storage durations and safe temperatures must come from vetted food-safety guidance, not this assistant.'],
        ];
    }

    /** @return array<string, mixed> */
    private function menuAnswer(string $question, string $lower, array $location): array
    {
        $cuisine = $this->cuisineFromText($lower);
        $mealType = $this->mealTypeFromText($lower);
        $dietary = $this->dietaryFromText($lower);
        $occasion = $this->occasionFromText($lower);

        $result = $this->recommendations([
            'cuisine' => $cuisine,
            'meal_type' => $mealType,
            'dietary' => $dietary,
            'occasion' => $occasion,
            'query' => $cuisine === null && $mealType === null && $dietary === null ? $question : '',
        ]);

        $dishes = $result['dishes'];

        if ($dishes === []) {
            return [
                'status' => 'not_found',
                'summary' => 'I found no dish in the reference set for that request. Try a different cuisine, meal type or dietary preference.',
                'sections' => [],
                'follow_ups' => $this->suggestedQuestions(),
            ];
        }

        $wantsLocal = str_contains($lower, 'local') || str_contains($lower, 'ghana') || str_contains($lower, 'accra');

        if ($wantsLocal && ! $location['configured']) {
            return [
                'status' => 'needs_location',
                'summary' => 'Local recommendations need the restaurant location. Add the city and country in Settings → Restaurant Identity, then ask again.',
                'sections' => [],
                'follow_ups' => ['Show me Chinese menu ideas', 'Show me Italian menu ideas'],
                'limitations' => ['The restaurant location is not configured, so local cuisine cannot be selected automatically.'],
            ];
        }

        $lines = array_map(
            fn (array $dish): string => $dish['name'].' — '.$dish['description'].' ('.$dish['prep_minutes'] + $dish['cook_minutes'].' min, serves '.$dish['servings'].')',
            array_slice($dishes, 0, 6),
        );

        return [
            'status' => 'answered',
            'summary' => count($dishes).' ideas from the culinary reference set'.($cuisine ? ' for '.$this->cuisineMeta($cuisine)['label'].' cuisine' : '').($mealType ? ' at '.$mealType : '').'.',
            'dishes' => array_slice($dishes, 0, 6),
            'sections' => [
                ['heading' => 'Menu ideas', 'lines' => $lines],
                ['heading' => 'Next step', 'lines' => [
                    'Open a dish to see its ingredients, method and plating.',
                    'Review cost and availability with the kitchen before anything is added to the menu.',
                ]],
            ],
            'follow_ups' => array_values(array_filter([
                isset($dishes[0]) ? 'Give me the recipe for '.$dishes[0]['name'] : null,
                isset($dishes[1]) ? 'Give me the recipe for '.$dishes[1]['name'] : null,
                'Suggest a cheaper ingredient alternative',
            ])),
        ];
    }

    /* --------------------------------------------------------------------- */
    /* Helpers                                                               */
    /* --------------------------------------------------------------------- */

    /**
     * The configured restaurant location. Never guessed and never taken from a
     * visitor's device.
     *
     * @return array<string, mixed>
     */
    private function location(): array
    {
        $city = $this->nullableString(RestaurantSetting::getValue('restaurant_city'));
        $country = $this->nullableString(RestaurantSetting::getValue('restaurant_country'));
        $address = $this->nullableString(RestaurantSetting::getValue('restaurant_address'));
        $latitude = $this->nullableString(RestaurantSetting::getValue('location_latitude'));
        $longitude = $this->nullableString(RestaurantSetting::getValue('location_longitude'));

        $configured = $city !== null && $country !== null;

        return [
            'configured' => $configured,
            'city' => $city,
            'country' => $country,
            'address' => $address,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'label' => $configured ? trim($city.', '.$country) : null,
            'source' => 'restaurant_settings',
            'note' => $configured
                ? 'Location comes from the restaurant settings configured by an administrator.'
                : 'Set the restaurant city and country in Settings → Restaurant Identity to enable local recommendations.',
        ];
    }

    /** @return list<array<string, mixed>> */
    private function dishes(): array
    {
        return array_values(config('culinary.dishes', []));
    }

    /** @return array<string, mixed> */
    private function cuisineMeta(string $slug): array
    {
        foreach (config('culinary.cuisines', []) as $cuisine) {
            if ($cuisine['slug'] === $slug) return $cuisine;
        }

        return ['slug' => $slug, 'label' => Str::title(str_replace('-', ' ', $slug)), 'region' => '', 'local_for' => []];
    }

    /** @param array<string, mixed> $cuisine */
    private function isLocalCuisine(array $cuisine, array $location): bool
    {
        if (! $location['configured']) return false;

        $country = $this->normalise((string) $location['country']);
        foreach ($cuisine['local_for'] ?? [] as $candidate) {
            $normalised = $this->normalise((string) $candidate);
            if ($normalised !== '' && ($normalised === $country || strlen($normalised) === 2 && $normalised === substr($country, 0, 2))) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private function menuSnapshot(): array
    {
        $items = MenuItem::query()
            ->orderBy('name')
            ->limit(200)
            ->get(['id', 'name', 'price', 'is_available']);

        return [
            'items' => $items->map(fn (MenuItem $item): array => [
                'id' => $item->id,
                'name' => (string) $item->name,
                'price' => (string) $item->price,
                'available' => (bool) $item->is_available,
            ])->all(),
            'note' => 'Existing menu items are read only and never modified by culinary suggestions.',
        ];
    }

    /**
     * @param  array<string, mixed>  $dish
     * @return array<string, mixed>
     */
    private function summarise(array $dish, bool $local, bool $onMenu): array
    {
        $cuisine = $this->cuisineMeta($dish['cuisine']);

        return [
            'slug' => $dish['slug'],
            'name' => $dish['name'],
            'cuisine' => $dish['cuisine'],
            'cuisine_label' => $cuisine['label'],
            'region' => $cuisine['region'],
            'description' => $dish['description'],
            'meal_types' => $dish['meal_types'],
            'occasions' => $dish['occasions'],
            'dietary' => $dish['dietary'],
            'allergens' => $dish['allergens'],
            'servings' => $dish['servings'],
            'prep_minutes' => $dish['prep_minutes'],
            'cook_minutes' => $dish['cook_minutes'],
            'total_minutes' => $dish['prep_minutes'] + $dish['cook_minutes'],
            'menu_category' => $dish['menu_category'],
            'local' => $local,
            'on_menu' => $onMenu,
            'nutrition_estimate' => $dish['nutrition_estimate'],
            'verification_required' => (bool) ($dish['verification_required'] ?? true),
        ];
    }

    /**
     * @param  array<string, mixed>  $dish
     * @return array<string, mixed>
     */
    private function detail(array $dish): array
    {
        return [
            'ingredients' => $dish['ingredients'],
            'equipment' => $dish['equipment'],
            'steps' => $dish['steps'],
            'cooking_method' => $dish['cooking_method'],
            'plating' => $dish['plating'],
            'accompaniments' => $dish['accompaniments'],
            'storage' => $dish['storage'],
            'variations' => $dish['variations'],
            'allergens' => $dish['allergens'],
            'nutrition_estimate' => $dish['nutrition_estimate'],
            'sources' => $dish['sources'],
            'verification_required' => (bool) ($dish['verification_required'] ?? true),
        ];
    }

    /** @return array<string, mixed> */
    private function provider(): array
    {
        $external = (bool) config('culinary.research.external_enabled', false);

        return [
            'name' => 'local_knowledge_base',
            'label' => 'Local culinary knowledge base (no external provider)',
            'status' => 'available',
            'external' => $external,
            'research' => [
                'external_enabled' => $external,
                'provider' => (string) config('culinary.research.provider', 'local_knowledge_base'),
                'note' => $external
                    ? 'External research is enabled by configuration; results must cite their source.'
                    : 'External research is disabled. Answers come from the shipped reference set and your own menu.',
            ],
        ];
    }

    /** @return list<string> */
    private function limitations(array $location): array
    {
        return array_values(array_filter([
            'The reference set is a starting point for the kitchen, not an approved menu.',
            'Nutrition values are estimates and allergens must be confirmed with suppliers.',
            $location['configured'] ? null : 'Local cuisine is unavailable until the restaurant city and country are configured.',
            'No external provider is enabled, so answers are limited to the shipped reference set.',
        ]));
    }

    /**
     * Scale the reference ingredient quantities to another cover count.
     *
     * Only numbers are multiplied; units, ranges ("1–2"), fractions ("1/2 tsp")
     * and multi-part quantities keep their wording. A quantity with no number
     * ("to taste") is returned unchanged, so nothing is invented.
     */
    private function scaleIngredients(array $dish, float $factor): array
    {
        return array_map(function (array $ingredient) use ($factor): array {
            return array_merge($ingredient, [
                'quantity' => $this->scaleQuantity((string) ($ingredient['quantity'] ?? ''), $factor),
                'reference_quantity' => (string) ($ingredient['quantity'] ?? ''),
            ]);
        }, (array) ($dish['ingredients'] ?? []));
    }

    /** @return string */
    private function scaleQuantity(string $quantity, float $factor): string
    {
        if (preg_match('/\d/', $quantity) === false) return $quantity;

        return preg_replace_callback('/(\d+\/\d+)|(\d+(?:\.\d+)?)/', function (array $match) use ($factor): string {
            $raw = (string) $match[0];

            if (str_contains($raw, '/')) {
                $parts = explode('/', $raw);

                return $this->formatQuantity(((float) $parts[0]) / ((float) $parts[1]) * $factor);
            }

            return $this->formatQuantity(((float) $raw) * $factor);
        }, $quantity);
    }

    /** @return string */
    private function formatQuantity(float $value): string
    {
        if ($value <= 0) return '0';

        $decimals = $value >= 10 ? 0 : ($value >= 1 ? 1 : 2);
        $text = number_format($value, $decimals, '.', '');

        if (str_contains($text, '.') === false) return $text;

        return preg_replace('/\.?0+$/', '', $text) ?? $text;
    }

    /** @return array<string, mixed> */
    private function findDishBySlug(string $slug): ?array
    {
        foreach ($this->dishes() as $dish) {
            if ($dish['slug'] === $slug) return $dish;
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $contextDishes
     * @return array<string, mixed>|null
     */
    private function resolveDish(string $lower, array $contextDishes): ?array
    {
        // Ordinal references resolve against the dishes already discussed.
        foreach (['first' => 0, 'second' => 1, 'third' => 2, 'fourth' => 3] as $word => $index) {
            if (preg_match('/\b'.$word.'\b/', $lower) === 1 && isset($contextDishes[$index])) {
                return $contextDishes[$index];
            }
        }

        if (isset($contextDishes[0]) && (str_contains($lower, 'that recipe') || str_contains($lower, 'that dish') || str_contains($lower, 'this recipe') || str_contains($lower, 'same dish'))) {
            return $contextDishes[0];
        }

        // A named dish in the knowledge base always wins.
        $best = null;
        $bestLength = 0;
        foreach ($this->dishes() as $dish) {
            $name = $this->normalise($dish['name']);
            if (str_contains($lower, $name) && strlen($name) > $bestLength) {
                $best = $dish;
                $bestLength = strlen($name);
            }

            foreach (preg_split('/\s+/', $name) ?: [] as $token) {
                if (strlen($token) >= 5 && str_contains($lower, $token) && strlen($token) > $bestLength) {
                    $best = $dish;
                    $bestLength = strlen($token);
                }
            }
        }

        if ($best !== null) return $best;

        return $contextDishes[0] ?? null;
    }

    /**
     * @param  array<string, mixed>  $dish
     * @return list<array{ingredient: string, alternatives: list<string>, note: string}>
     */
    private function substitutions(array $dish, bool $cheaper): array
    {
        $rules = [
            'groundnut paste' => ['roasted sunflower-seed butter', 'smooth peanut-free nut butter'],
            'pecorino' => ['parmesan', 'a firm vegetarian hard cheese'],
            'chicken thigh' => ['chicken drumstick', 'firm white fish for a lighter plate'],
            'chicken breast' => ['chicken thigh (more forgiving on the grill)', 'firm tofu for a vegetarian bowl'],
            'beef' => ['minced turkey', 'finely chopped mushrooms for a vegetarian version'],
            'scotch bonnet' => ['habanero', 'a mild chilli with a pinch of cayenne'],
            'tilapia' => ['sea bass', 'snapper'],
            'arborio rice' => ['carnaroli rice', 'short-grain pudding rice'],
            'preserved lemon' => ['lemon zest with a pinch of salt', 'chopped capers'],
            'greek yoghurt' => ['coconut yoghurt for a dairy-free bowl', 'tahini loosened with lemon and water'],
            'palm oil' => ['a neutral oil with smoked paprika for colour', 'annatto-infused oil'],
        ];

        $rows = [];
        foreach ($dish['ingredients'] as $ingredient) {
            $name = $this->normalise($ingredient['item']);
            foreach ($rules as $keyword => $alternatives) {
                if (str_contains($name, $keyword)) {
                    $rows[] = [
                        'ingredient' => $ingredient['item'],
                        'alternatives' => array_slice($alternatives, 0, $cheaper ? 2 : 3),
                        'note' => $cheaper ? 'Confirm the local price before switching.' : 'Confirm availability and allergen impact.',
                    ];
                    break;
                }
            }
        }

        if ($rows === []) {
            $rows[] = [
                'ingredient' => $dish['ingredients'][0]['item'] ?? 'the main ingredient',
                'alternatives' => ['the closest seasonal local equivalent'],
                'note' => 'No curated substitution exists for this dish; the kitchen should test a replacement before changing the recipe.',
            ];
        }

        return array_slice($rows, 0, 4);
    }

    /** @return list<array{slug: string, name: string}> */
    private function contextDishes(mixed $raw): array
    {
        if (! is_array($raw)) return [];

        $dishes = [];
        foreach (array_slice($raw, 0, 8) as $entry) {
            $slug = is_array($entry) ? (string) ($entry['slug'] ?? '') : '';
            $dish = $slug !== '' ? $this->findDishBySlug($slug) : null;
            if ($dish !== null) {
                $dishes[] = $dish;
                continue;
            }

            $name = is_array($entry) ? (string) ($entry['name'] ?? '') : '';
            if ($name !== '') {
                $match = $this->resolveDish($this->normalise($name), []);
                if ($match !== null) $dishes[] = $match;
            }
        }

        return $dishes;
    }

    private function intent(string $lower): string
    {
        return match (true) {
            (bool) preg_match('/\b(allergen|allergy|allergies|nut[- ]free|gluten[- ]free)\b/', $lower) => 'allergen',
            (bool) preg_match('/\b(substitute|substitution|alternative|replace|swap)\b/', $lower) => 'substitution',
            (bool) preg_match('/\b(store|storage|keep|safe temperature|reheat|food safety|shelf life)\b/', $lower) => 'safety',
            (bool) preg_match('/\b(recipe|how do i (make|cook)|how to (make|cook)|prepare|method|ingredients for)\b/', $lower) => 'recipe',
            default => 'menu',
        };
    }

    private function cuisineFromText(string $lower): ?string
    {
        $map = [
            'ghanaian' => ['ghanaian', 'ghana', 'accra', 'waakye', 'jollof', 'banku', 'fufu'],
            'nigerian' => ['nigerian', 'nigeria'],
            'chinese' => ['chinese', 'china', 'sichuan', 'cantonese'],
            'italian' => ['italian', 'italy', 'pasta', 'risotto'],
            'north-african' => ['moroccan', 'morocco', 'tagine', 'north african'],
            'east-african' => ['ethiopian', 'ethiopia', 'east african'],
            'continental' => ['continental', 'european'],
            'fusion' => ['fusion', 'bowl'],
        ];

        foreach ($map as $slug => $keywords) {
            foreach ($keywords as $keyword) {
                if (str_contains($lower, $keyword)) return $slug;
            }
        }

        return null;
    }

    private function mealTypeFromText(string $lower): ?string
    {
        foreach (['breakfast', 'lunch', 'dinner', 'snack'] as $meal) {
            if (str_contains($lower, $meal)) return $meal;
        }

        if (str_contains($lower, 'event') || str_contains($lower, 'party')) return 'event';

        return null;
    }

    private function dietaryFromText(string $lower): ?string
    {
        foreach (config('culinary.dietary', []) as $dietary) {
            if (str_contains($lower, str_replace('-', ' ', $dietary))) return $dietary;
        }

        if (str_contains($lower, 'vegan')) return 'vegan';

        return null;
    }

    private function occasionFromText(string $lower): ?string
    {
        return match (true) {
            str_contains($lower, 'corporate') || str_contains($lower, 'office') => 'corporate',
            str_contains($lower, 'school') => 'school',
            str_contains($lower, 'celebration') || str_contains($lower, 'party') => 'celebration',
            str_contains($lower, 'buffet') => 'buffet',
            default => null,
        };
    }

    /** @return list<string> */
    private function suggestedQuestions(): array
    {
        return [
            'Suggest a Ghanaian lunch menu',
            'Give me a recipe for Kung Pao chicken',
            'Which Italian dishes suit a corporate lunch?',
            'Suggest a vegetarian dinner menu',
            'What are the allergens in mapo tofu?',
        ];
    }

    /**
     * @param  array<string, mixed>  $answer
     * @param  array<string, mixed>  $provider
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private function record(User $user, string $question, string $status, array $answer, array $provider, float $started, array $parameters): array
    {
        $duration = (int) round((microtime(true) - $started) * 1000);

        $exchange = IntelligenceAssistantExchange::create([
            'reference' => (string) Str::uuid(),
            'user_id' => $user->id,
            'question' => Str::limit($question, 500, ''),
            'tool' => 'culinary.ask',
            'status' => in_array($status, IntelligenceAssistantExchange::STATUSES, true) ? $status : 'answered',
            'parameters' => $parameters === [] ? null : $parameters,
            'sources' => [['type' => 'local_knowledge_base', 'description' => 'Shipped culinary reference set']],
            'response' => ['answer' => $answer['summary'] ?? null, 'intent' => $parameters['intent'] ?? null],
            'provider' => $provider['name'],
            'duration_ms' => $duration,
        ]);

        $this->audit->log($user, 'intelligence.culinary_question', 'Culinary intelligence question answered', $exchange, null, [
            'status' => $status,
            'intent' => $parameters['intent'] ?? null,
        ]);

        return [
            'reference' => $exchange->reference,
            'status' => $status,
            'question' => $question,
            'provider' => $provider,
            'generated_from' => 'local_knowledge_base',
            'duration_ms' => $duration,
            'created_at' => $exchange->created_at?->toDateTimeString(),
        ] + $answer;
    }

    private function normalise(string $value): string
    {
        return trim(preg_replace('/\s+/', ' ', mb_strtolower($value)) ?? '');
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) return null;
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
