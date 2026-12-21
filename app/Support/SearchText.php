<?php

namespace App\Support;

/**
 * Normalises text so that "K-Type", "K type" and "ktype", or "SS 310" and "ss310",
 * all find the same product.
 */
class SearchText
{
    /** Lower-case words with punctuation removed: "K-Type 36\"" => "k type 36". */
    public static function normalise(?string $text): string
    {
        $text = mb_strtolower((string) $text);
        $text = preg_replace('/[^\p{L}\p{N}.]+/u', ' ', $text);

        return trim(preg_replace('/\s+/', ' ', $text));
    }

    /** Builds the stored search column: every value both spaced and squashed together. */
    public static function build(array $values): string
    {
        $parts = [];
        foreach ($values as $value) {
            $normal = self::normalise($value);
            if ($normal === '') {
                continue;
            }
            $parts[] = $normal;
            if (str_contains($normal, ' ')) {
                $parts[] = str_replace(' ', '', $normal);
            }
        }

        return ' '.implode(' | ', array_unique($parts)).' ';
    }

    /** Splits what staff typed into search words. */
    public static function terms(string $search): array
    {
        return array_values(array_filter(explode(' ', self::normalise($search)), fn ($t) => $t !== ''));
    }
}
