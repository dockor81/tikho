<?php
declare(strict_types=1);

namespace Tikho;

defined('TIKHO_CORE') || exit;

/**
 * Настройки счётчика. Неверные значения молча заменяются значениями по умолчанию,
 * чтобы опечатка в настройках не останавливала приём.
 */
final class Config
{
    public const MODE_OFF = 'off';
    public const MODE_TEST = 'test';
    public const MODE_ON = 'on';

    /**
     * Слова в строке браузера, по которым отправка считается роботом (без учёта регистра).
     * Главный робот, исполняющий JS на обычных сайтах, — рендер-боты поисковиков: их ловит «bot».
     */
    public const DEFAULT_BOTS = [
        'bot', 'crawl', 'spider', 'slurp', 'preview', 'facebookexternalhit', 'headless',
        'lighthouse', 'pagespeed', 'python', 'curl', 'wget', 'httpclient', 'java/', 'go-http',
        'axios', 'node-fetch', 'phantom', 'selenium', 'playwright', 'puppeteer', 'scrapy', 'monitor',
    ];

    private const DEFAULTS = [
        // off — не принимать, test — только с проверочным ключом, on — для всех.
        'mode' => self::MODE_TEST,
        'test_key' => '',
        'export_key' => '',
        // Часовой пояс отчётов. В базе время хранится в UTC с точностью до часа.
        'timezone' => 'Europe/Moscow',
        'retention_days' => 400,
        'bots' => self::DEFAULT_BOTS,
        'max_events' => 50,
        'max_body' => 16384,
        // Защита от накрутки: не больше стольких НОВЫХ строк счётчиков в час. Повторы уже известных строк
        // считаются всегда, сверх потолка новые значения сводятся в «(другое)». 0 — без ограничения.
        // Час входит в строку, поэтому и обычный просмотр создаёт за час до 5–6 новых строк (вход, прокрутка, время):
        // 10 000 — запас примерно на 1500–3000 просмотров в час.
        'max_new_rows' => 10000,
        // Если список не пуст, приём только со страниц этих сайтов (по заголовку Origin).
        'allowed_hosts' => [],
        // Свои события: tikho('имя') и data-tikho-event.
        'custom_events' => true,
    ];

    /** @var array<string, mixed> */
    private array $values;

    /** @param array<string, mixed> $values */
    public function __construct(array $values = [])
    {
        $v = self::DEFAULTS;

        $mode = $values['mode'] ?? null;
        if (in_array($mode, [self::MODE_OFF, self::MODE_TEST, self::MODE_ON], true)) {
            $v['mode'] = $mode;
        }

        foreach (['test_key', 'export_key'] as $name) {
            if (isset($values[$name]) && is_string($values[$name])) {
                $v[$name] = Text::clean($values[$name], 64);
            }
        }

        if (isset($values['timezone']) && is_string($values['timezone']) && self::validTimezone($values['timezone'])) {
            $v['timezone'] = $values['timezone'];
        }

        $v['retention_days'] = self::intIn($values['retention_days'] ?? null, 1, 3650, $v['retention_days']);
        $v['max_events'] = self::intIn($values['max_events'] ?? null, 1, 200, $v['max_events']);
        $v['max_body'] = self::intIn($values['max_body'] ?? null, 1024, 65536, $v['max_body']);
        $v['max_new_rows'] = self::intIn($values['max_new_rows'] ?? null, 0, 1_000_000, $v['max_new_rows']);

        if (array_key_exists('bots', $values)) {
            $v['bots'] = self::words($values['bots'], 100);
        }

        if (array_key_exists('allowed_hosts', $values)) {
            $hosts = [];
            foreach (self::words($values['allowed_hosts'], 100) as $host) {
                $hosts[] = preg_replace('/^www\./', '', $host);
            }
            $v['allowed_hosts'] = array_values(array_unique($hosts));
        }

        if (isset($values['custom_events'])) {
            $v['custom_events'] = (bool) $values['custom_events'];
        }

        $this->values = $v;
    }

    public function mode(): string
    {
        return $this->values['mode'];
    }

    public function testKey(): string
    {
        return $this->values['test_key'];
    }

    public function exportKey(): string
    {
        return $this->values['export_key'];
    }

    public function timezone(): string
    {
        return $this->values['timezone'];
    }

    public function retentionDays(): int
    {
        return $this->values['retention_days'];
    }

    /** @return list<string> */
    public function bots(): array
    {
        return $this->values['bots'];
    }

    public function maxEvents(): int
    {
        return $this->values['max_events'];
    }

    public function maxBody(): int
    {
        return $this->values['max_body'];
    }

    public function maxNewRows(): int
    {
        return $this->values['max_new_rows'];
    }

    /** @return list<string> */
    public function allowedHosts(): array
    {
        return $this->values['allowed_hosts'];
    }

    public function customEvents(): bool
    {
        return $this->values['custom_events'];
    }

    /** Совпадает ли ключ с проверочным. Пустой ключ не совпадает никогда. */
    public function isTestKey(string $key): bool
    {
        return $this->values['test_key'] !== '' && $key !== '' && hash_equals($this->values['test_key'], $key);
    }

    /** Совпадает ли ключ с ключом выгрузки. Пустой ключ не совпадает никогда. */
    public function isExportKey(string $key): bool
    {
        return $this->values['export_key'] !== '' && $key !== '' && hash_equals($this->values['export_key'], $key);
    }

    /** Все настройки одним массивом, например для сохранения. */
    public function toArray(): array
    {
        return $this->values;
    }

    /** Случайный ключ для проверки или выгрузки. */
    public static function newKey(): string
    {
        return bin2hex(random_bytes(16));
    }

    private static function validTimezone(string $name): bool
    {
        try {
            new \DateTimeZone($name);
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    /** @param mixed $value */
    private static function intIn($value, int $min, int $max, int $default): int
    {
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            $value = (int) $value;
            if ($value >= $min && $value <= $max) {
                return $value;
            }
        }
        return $default;
    }

    /**
     * Список слов из массива или текста (по строке или через запятую): в нижнем регистре, без повторов.
     *
     * @param mixed $value
     * @return list<string>
     */
    private static function words($value, int $max): array
    {
        if (is_string($value)) {
            $value = preg_split('/[\r\n,]+/', $value) ?: [];
        }
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $word) {
            if (!is_string($word)) {
                continue;
            }
            $word = strtolower(Text::clean($word, 100));
            if ($word !== '') {
                $out[$word] = true;
            }
            if (count($out) >= $max) {
                break;
            }
        }
        // Ключи-числа PHP превращает в int, возвращаем строки.
        return array_map('strval', array_keys($out));
    }
}
