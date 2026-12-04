<?php

namespace App\Services\Intelligence\Culinary;

/**
 * The offline culinary reference.
 *
 * A curated, versioned JSON file ships with the application so the culinary
 * workspace still answers useful questions when no AI provider is configured or
 * the network is unavailable. Every entry is labelled as internal working
 * guidance — never as a published or approved restaurant recipe.
 */
class CulinaryKnowledgeBase
{
    /** @var array<string, mixed>|null */
    private static ?array $cache = null;

    /** @return array<string, mixed> */
    public function document(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $path = resource_path('culinary/knowledge.json');
        $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        self::$cache = is_array($decoded) && isset($decoded['recipes']) && is_array($decoded['recipes'])
            ? $decoded
            : ['version' => 0, 'updated_at' => null, 'recipes' => []];

        return self::$cache;
    }

    /** @return list<array<string, mixed>> */
    public function recipes(): array
    {
        return array_values(array_filter($this->document()['recipes'] ?? [], 'is_array'));
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        foreach ($this->recipes() as $recipe) {
            if (($recipe['id'] ?? null) === $id) {
                return $recipe;
            }
        }

        return null;
    }

    /** @return array{recipes: int, cuisines: list<string>, updated_at: string|null} */
    public function stats(): array
    {
        $cuisines = [];

        foreach ($this->recipes() as $recipe) {
            $cuisine = (string) ($recipe['cuisine'] ?? '');
            if ($cuisine !== '') {
                $cuisines[$cuisine] = true;
            }
        }

        return [
            'recipes' => count($this->recipes()),
            'cuisines' => array_keys($cuisines),
            'updated_at' => $this->document()['updated_at'] ?? null,
        ];
    }

    /** Every distinct cuisine the reference covers, for the workspace filters. */
    public function cuisines(): array
    {
        return $this->stats()['cuisines'];
    }

    /**
     * Filter and rank the reference.
     *
     * Filters are matched case-insensitively; a blank filter means "any". Each
     * matching filter scores a recipe so the most specific matches come first.
     *
     * @param  array{cuisine?: ?string, meal_type?: ?string, occasion?: ?string, dietary?: ?string, ingredient?: ?string, scope?: ?string, query?: ?string}  $filters
     * @return list<array<string, mixed>>
     */
    public function search(array $filters, int $limit = 6): array
    {
        $cuisine = $this->needle($filters['cuisine'] ?? null);
        $mealType = $this->needle($filters['meal_type'] ?? null);
        $occasion = $this->needle($filters['occasion'] ?? null);
        $dietary = $this->needle($filters['dietary'] ?? null);
        $ingredient = $this->needle($filters['ingredient'] ?? null);
        $query = $this->needle($filters['query'] ?? null);
        $scope = $this->needle($filters['scope'] ?? null);

        $scored = [];

        foreach ($this->recipes() as $recipe) {
            $score = 0;

            if ($scope === 'local') {
                if (($recipe['local'] ?? false) !== true) continue;
                $score += 3;
            } elseif ($scope === 'international') {
                if (($recipe['local'] ?? false) === true) continue;
                $score += 1;
            }

            if ($cuisine !== null) {
                if ($this->matches((string) ($recipe['cuisine'] ?? ''), $cuisine)) {
                    $score += 4;
                } elseif ($this->contains($recipe, $cuisine)) {
                    $score += 1;
                } else {
                    continue;
                }
            }

            if ($mealType !== null) {
                if (! $this->inList($recipe['meal_types'] ?? [], $mealType)) continue;
                $score += 2;
            }

            if ($occasion !== null) {
                if (! $this->inList($recipe['occasions'] ?? [], $occasion)) continue;
                $score += 2;
            }

            if ($dietary !== null) {
                if (! $this->inList($recipe['dietary'] ?? [], $dietary)) continue;
                $score += 3;
            }

            if ($ingredient !== null) {
                $hitsIngredients = $this->ingredientsMention($recipe, $ingredient);
                $hitsKeywords = $this->inList($recipe['keywords'] ?? [], $ingredient);
                if (! $hitsIngredients && ! $hitsKeywords) continue;
                $score += $hitsIngredients ? 3 : 1;
            }

            if ($query !== null) {
                $hits = $this->contains($recipe, $query);
                if (! $hits) continue;
                $score += 2;
            }

            $scored[] = ['score' => $score, 'recipe' => $recipe];
        }

        usort($scored, fn (array $a, array $b) => $b['score'] <=> $a['score']);

        return array_map(fn (array $entry) => $entry['recipe'], array_slice($scored, 0, $limit));
    }

    /** Find the recipe a follow-up question is most likely about. */
    public function matchByName(string $text): ?array
    {
        $needle = $this->needle($text);
        if ($needle === null) {
            return null;
        }

        $best = null;
        $bestLength = 0;

        foreach ($this->recipes() as $recipe) {
            $candidates = array_merge(
                [(string) ($recipe['name'] ?? '')],
                array_map('strval', $recipe['keywords'] ?? []),
            );

            foreach ($candidates as $candidate) {
                $candidate = mb_strtolower(trim($candidate));
                if ($candidate === '' || mb_strlen($candidate) < 4) continue;

                if (str_contains($needle, $candidate) && mb_strlen($candidate) > $bestLength) {
                    $best = $recipe;
                    $bestLength = mb_strlen($candidate);
                }
            }
        }

        return $best;
    }

    private function needle(?string $value): ?string
    {
        $value = $value === null ? '' : mb_strtolower(trim($value));

        return $value === '' ? null : $value;
    }

    private function matches(string $haystack, string $needle): bool
    {
        return str_contains(mb_strtolower($haystack), $needle);
    }

    private function inList(mixed $values, string $needle): bool
    {
        if (! is_array($values)) {
            return false;
        }

        foreach ($values as $value) {
            $value = mb_strtolower((string) $value);
            if ($value === $needle || str_contains($value, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function ingredientsMention(array $recipe, string $needle): bool
    {
        foreach ($recipe['ingredients'] ?? [] as $ingredient) {
            $item = mb_strtolower((string) (is_array($ingredient) ? ($ingredient['item'] ?? '') : $ingredient));
            if ($item !== '' && str_contains($item, $needle)) {
                return true;
            }
        }

        return false;
    }

    /** Free-text match across the fields a cook would search. */
    private function contains(array $recipe, string $needle): bool
    {
        $fields = [
            (string) ($recipe['name'] ?? ''),
            (string) ($recipe['description'] ?? ''),
            (string) ($recipe['cuisine'] ?? ''),
            (string) ($recipe['region'] ?? ''),
            (string) ($recipe['menu_category'] ?? ''),
            implode(' ', array_map('strval', $recipe['keywords'] ?? [])),
        ];

        foreach ($recipe['ingredients'] ?? [] as $ingredient) {
            $fields[] = (string) (is_array($ingredient) ? ($ingredient['item'] ?? '') : $ingredient);
        }

        foreach ($fields as $field) {
            if ($field !== '' && str_contains(mb_strtolower($field), $needle)) {
                return true;
            }
        }

        return false;
    }
}
