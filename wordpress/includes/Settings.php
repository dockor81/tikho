<?php
declare(strict_types=1);

namespace Tikho\WordPress;

use Tikho\Config;

defined('ABSPATH') || exit;

/**
 * Настройки плагина в опции tikho_settings. Читаются и в облегчённом приёмнике (SHORTINIT),
 * поэтому здесь только get_option/update_option и функции PHP.
 */
final class Settings
{
    public const OPTION = 'tikho_settings';
    public const DB_OPTION = 'tikho_db_version';
    public const DB_VERSION = '1';

    /** Настройки сайта, которых нет в основе счётчика. */
    private const SITE_DEFAULTS = [
        'exclude_staff' => true,  // не считать тех, кто может править сайт
        'ignore' => '',           // CSS-селектор исключений
        'forms' => '',            // '' — все формы, 'none' — не считать, иначе CSS-селектор
        'thanks' => '',           // начала адресов страниц «Спасибо» через запятую
        'spa' => true,            // смена страниц без перезагрузки
        'receiver' => 'fast',     // fast — receive.php, rest — REST API WordPress
    ];

    /** @return array<string, mixed> все настройки с проверенными значениями */
    public static function all(): array
    {
        $saved = get_option(self::OPTION, []);
        if (!is_array($saved)) {
            $saved = [];
        }
        return (new Config($saved))->toArray() + self::site($saved + self::SITE_DEFAULTS);
    }

    /** @param array<string, mixed>|null $values */
    public static function config(?array $values = null): Config
    {
        return new Config($values ?? self::all());
    }

    /**
     * Сохраняет настройки: новые значения поверх текущих, всё проверяется заново.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public static function save(array $values): array
    {
        $merged = $values + self::all();
        $clean = (new Config($merged))->toArray() + self::site($merged);
        update_option(self::OPTION, $clean, true);
        return $clean;
    }

    /**
     * Первая установка или обновление: ключи, часовой пояс сайта и свой домен.
     *
     * @return array<string, mixed>
     */
    public static function ensure(): array
    {
        $saved = get_option(self::OPTION, null);
        $values = self::all();
        if (!is_array($saved)) {
            $timezone = function_exists('wp_timezone_string') ? wp_timezone_string() : '';
            if ($timezone !== '' && (new Config(['timezone' => $timezone]))->timezone() === $timezone) {
                $values['timezone'] = $timezone;
            }
            $host = function_exists('home_url') ? (string) wp_parse_url(home_url(), PHP_URL_HOST) : '';
            $values['allowed_hosts'] = $host !== '' ? [$host] : [];
        }
        foreach (['test_key', 'export_key'] as $key) {
            if ($values[$key] === '') {
                $values[$key] = Config::newKey();
            }
        }
        return self::save($values);
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function site(array $values): array
    {
        $text = static function ($value, int $max): string {
            return is_string($value) ? substr(trim(strip_tags($value)), 0, $max) : '';
        };
        $forms = $text($values['forms'] ?? '', 500);
        return [
            'exclude_staff' => !empty($values['exclude_staff']),
            'ignore' => $text($values['ignore'] ?? '', 500),
            'forms' => $forms,
            'thanks' => $text($values['thanks'] ?? '', 1000),
            'spa' => !empty($values['spa']),
            'receiver' => ($values['receiver'] ?? '') === 'rest' ? 'rest' : 'fast',
        ];
    }
}
