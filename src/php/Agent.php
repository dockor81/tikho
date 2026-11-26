<?php
declare(strict_types=1);

namespace Tikho;

defined('TIKHO_CORE') || exit;

/**
 * Разбор строки браузера. Сама строка нигде не сохраняется: из неё берутся только
 * короткие слова — тип устройства, система и браузер — и признак робота.
 */
final class Agent
{
    /** Устройства и браузеры, в названии которых случайно есть слово из списка роботов. */
    private const NOT_BOTS = ['cubot'];

    /**
     * Короткое имя робота (например, «yandexbot») или null, если это не робот.
     *
     * @param list<string> $words слова-признаки в нижнем регистре
     */
    public static function bot(string $userAgent, array $words): ?string
    {
        $low = strtolower($userAgent);
        $length = strlen($low);
        foreach ($words as $word) {
            $offset = 0;
            while (($pos = strpos($low, $word, $offset)) !== false) {
                $offset = $pos + 1;
                $start = $pos;
                while ($start > 0 && self::isNameChar($low[$start - 1])) {
                    $start--;
                }
                $end = $pos + strlen($word);
                while ($end < $length && self::isNameChar($low[$end])) {
                    $end++;
                }
                $name = (string) strtok(substr($low, $start, $end - $start), '/');
                $name = trim($name, '-_.');
                if (in_array($name, self::NOT_BOTS, true)) {
                    continue;
                }
                return substr($name !== '' ? $name : $word, 0, 60);
            }
        }
        return null;
    }

    /** desktop, mobile, tablet или tv. */
    public static function device(string $userAgent): string
    {
        if (preg_match('/smart-?tv|hbbtv|netcast|web0s|bravia|tv safari|googletv|android tv|crkey|appletv/i', $userAgent)) {
            return 'tv';
        }
        if (preg_match('/ipad|tablet|kindle|silk\/|playbook|android(?!.*mobi)/i', $userAgent)) {
            return 'tablet';
        }
        if (preg_match('/mobi|iphone|ipod|android|windows phone|opera mini/i', $userAgent)) {
            return 'mobile';
        }
        return 'desktop';
    }

    /** ios, android, windows, mac, chromeos, linux или other. */
    public static function os(string $userAgent): string
    {
        $rules = [
            'ios' => '/iphone|ipad|ipod/i',
            'android' => '/android/i',
            'windows' => '/windows/i',
            'chromeos' => '/cros/i',
            'mac' => '/macintosh|mac os x/i',
            'linux' => '/linux|x11/i',
        ];
        foreach ($rules as $name => $pattern) {
            if (preg_match($pattern, $userAgent)) {
                return $name;
            }
        }
        return 'other';
    }

    /** yandex, edge, opera, samsung, firefox, chrome, safari или other. Порядок проверок важен. */
    public static function browser(string $userAgent): string
    {
        $rules = [
            'yandex' => '/yabrowser|yasearchbrowser|yandexsearch/i',
            'edge' => '/edg(e|a|ios)?\//i',
            'opera' => '/opr\/|opera|opt\//i',
            'samsung' => '/samsungbrowser/i',
            'firefox' => '/firefox|fxios/i',
            'chrome' => '/chrome|crios|chromium/i',
            'safari' => '/safari/i',
        ];
        foreach ($rules as $name => $pattern) {
            if (preg_match($pattern, $userAgent)) {
                return $name;
            }
        }
        return 'other';
    }

    private static function isNameChar(string $char): bool
    {
        return ctype_alnum($char) || $char === '-' || $char === '_' || $char === '.';
    }
}
