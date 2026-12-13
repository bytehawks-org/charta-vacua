<?php

declare(strict_types=1);

namespace ChartaVacua\OpenApi;

/**
 * Helpers for the document model: arrays for objects and lists, `\stdClass`
 * only for an empty JSON object.
 */
final class Json
{
    private function __construct() {}

    /**
     * Converts a tree decoded with `json_decode($json, false)` to the document model.
     */
    public static function normalize(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $vars = get_object_vars($value);
            if ($vars === []) {
                return new \stdClass();
            }
            $result = [];
            foreach ($vars as $key => $item) {
                $result[(string) $key] = self::normalize($item);
            }

            return $result;
        }
        if (is_array($value)) {
            return array_map(self::normalize(...), $value);
        }

        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    public static function map(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $result = [];
        foreach ($value as $key => $item) {
            $result[(string) $key] = $item;
        }

        return $result;
    }
}
