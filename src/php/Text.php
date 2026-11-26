<?php
declare(strict_types=1);

namespace Tikho;

defined('TIKHO_CORE') || exit;

/**
 * Работа со строками без расширения mbstring: оно есть не на каждом хостинге.
 */
final class Text
{
    /** Чем заменяется похожее на личные данные. */
    public const HIDDEN = '(скрыто)';

    /**
     * Скрывает похожее на личные данные посетителя: e-mail (в том числе с %40), UUID, длинные коды
     * (hex от 16 символов), номера из 7 и больше цифр подряд и телефоны с пробелами, скобками
     * и дефисами от 10 цифр. Даты вида 2026-11-25 не трогает.
     * Сервисы рассылок часто подставляют e-mail и ID подписчика в UTM-метки — они не должны попасть в базу.
     *
     * $keepNumbers — для меток рекламы: номера кампаний, групп и объявлений ({campaign_id}, {ad_id})
     * не личные данные и нужны для отчётов. Тогда скрываются только телефоны: с «+» или 11 цифр,
     * начинающиеся с 7 или 8 (89001234567, 8 900 000-12-34).
     */
    public static function mask(string $value, bool $keepNumbers = false): string
    {
        if ($value === '') {
            return '';
        }
        $patterns = [
            '/[^\s@\/?#&=%]+(?:@|%40)[^\s@\/?#&=%]+\.[a-z]{2,}/iu',
            '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i',
            '/(?<![0-9a-z])[0-9a-f]{16,}(?![0-9a-z])/i',
        ];
        if ($keepNumbers) {
            $patterns[] = '/\+\d(?:[\s\-().]{0,3}\d){9,}/u';
            $patterns[] = '/(?<!\d)[78](?:[\s\-().]{0,3}\d){10}(?!\d)/u';
        } else {
            $patterns[] = '/\+?\d(?:[\s\-().]{0,3}\d){9,}/u';
            $patterns[] = '/(?<!\d)\d{7,}(?!\d)/u';
        }
        $masked = preg_replace($patterns, self::HIDDEN, $value);
        return is_string($masked) ? $masked : '';
    }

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
