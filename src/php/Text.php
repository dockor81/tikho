<?php
declare(strict_types=1);

namespace Tikho;

/**
 * Работа со строками без расширения mbstring: оно есть не на каждом хостинге.
 */
final class Text
{
    /** Убирает управляющие символы и пробелы по краям, обрезает до $max символов. */
    public static function clean(string $value, int $max): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]/u', '', $value);
        if (!is_string($value)) {
            return '';
        }
        return self::cut(trim($value), $max);
    }

    /** Обрезает строку UTF-8 до $max символов. Неверная UTF-8 превращается в пустую строку. */
    public static function cut(string $value, int $max): string
    {
        if ($max <= 0 || $value === '') {
            return '';
        }
        if (preg_match('/^.{0,' . $max . '}/su', $value, $m) !== 1) {
            return '';
        }
        return $m[0];
    }
}
