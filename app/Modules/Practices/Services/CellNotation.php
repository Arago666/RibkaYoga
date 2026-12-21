<?php

namespace App\Modules\Practices\Services;

/** Match the editor's cellNotation.ts. Only standalone symbols are notation. */
final class CellNotation
{
    private const TRANSITIONS = ['→', '↔', '=', '/'];
    private const MARKS = ['S', '★', 'СВ*'];

    public static function transitions(?string $note): array
    {
        return self::symbols($note, self::TRANSITIONS);
    }

    public static function marks(?string $note): array
    {
        return self::symbols($note, self::MARKS);
    }

    private static function symbols(?string $note, array $allowed): array
    {
        $parts = array_map('trim', preg_split('/[·;\n]+/u', $note ?? '') ?: []);

        return array_values(array_unique(array_intersect($parts, $allowed)));
    }

    public static function caption(?string $note): string
    {
        $parts = preg_split('/(\s*[·;\n]+\s*)/u', $note ?? '', -1, PREG_SPLIT_DELIM_CAPTURE);
        $caption = '';
        $hasSigns = false;
        for ($i = 0; $i < count($parts); $i += 2) {
            $part = trim($parts[$i]);
            if (in_array($part, self::MARKS, true) || in_array($part, self::TRANSITIONS, true)) {
                $hasSigns = true;
            } elseif ($part !== '') {
                $caption .= ($caption === '' ? '' : $parts[$i - 1]).$part;
            }
        }

        return $hasSigns ? $caption : ($note ?? '');
    }

    public static function positionNote(?string $note): ?string
    {
        return implode(' · ', self::transitions($note)) ?: null;
    }

    public static function underlined(string $note, int $position, int $count, bool $continues = false): bool
    {
        if (! preg_match('/^Подчёркнуто:\s*([\d\s–;]+)$/u', $note, $match)) {
            return false;
        }
        foreach (explode(';', $match[1]) as $range) {
            if (! preg_match('/^\s*(\d+)(?:\s*–\s*(\d+))?\s*$/u', $range, $bounds)) {
                continue;
            }
            $first = (int) $bounds[1];
            $last = (int) ($bounds[2] ?? $bounds[1]);
            if ($first >= 1 && $last <= $count && $position >= $first && ($continues ? $position < $last : $position <= $last)) {
                return true;
            }
        }

        return false;
    }
}
