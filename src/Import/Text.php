<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use Normalizer;

final class Text
{
    /** Valid UTF-8, NFC, no control or invisible characters, single spaces, trimmed. */
    public static function clean(string $value): string
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            // Legacy exporters (typically Excel on Windows) write Windows-1252.
            $value = mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
        }
        $value = (string) Normalizer::normalize($value, Normalizer::FORM_C);
        // \p{Z} covers non-breaking and other Unicode spaces.
        $value = (string) preg_replace('/[\p{Z}\s]+/u', ' ', $value);
        $value = (string) preg_replace('/[\p{Cc}\x{200B}\x{2060}\x{FEFF}]/u', '', $value);

        return trim($value, ' ');
    }

    /**
     * Re-cases a name only when it is entirely upper or entirely lower case, so that
     * deliberate casing such as "McDonald" or "van der Berg" survives.
     */
    public static function displayName(string $value): string
    {
        $name = str_replace(["\u{2019}", "\u{2018}", "\u{02BC}"], "'", self::clean($value));
        $isSingleCase = $name === mb_strtoupper($name, 'UTF-8') || $name === mb_strtolower($name, 'UTF-8');
        if (!$isSingleCase) {
            return $name;
        }

        return (string) preg_replace_callback(
            "/(^|[ \\-'])(\\p{Ll})/u",
            static fn (array $m): string => $m[1] . mb_strtoupper($m[2], 'UTF-8'),
            mb_strtolower($name, 'UTF-8'),
        );
    }
}
