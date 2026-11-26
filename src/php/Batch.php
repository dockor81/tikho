<?php
declare(strict_types=1);

namespace Tikho;

defined('TIKHO_CORE') || exit;

/**
 * Одна отправка со страницы после проверки. Всё, что не прошло проверку, отбрасывается.
 *
 * Формат (JSON):
 *   v  — версия формата, 1
 *   p  — путь страницы без параметров
 *   r  — домен, с которого пришли (если не свой)
 *   i  — 1, если переход по сайту, а источник визита неизвестен
 *   u  — [utm_source, utm_medium, utm_campaign, utm_content, utm_term] — источник визита
 *   r, u, a — источник визита: на страницах после входа скрипт повторяет их из памяти вкладки
 *   a  — 1, если на входе был признак рекламного клика (yclid, gclid)
 *   k  — проверочный ключ
 *   m  — способ отправки: b — sendBeacon, f — запасной fetch
 *   wd — 1, если страницу открыл автоматический браузер (без ключа — только сигнал, с ключом — вместе с событиями)
 *   e  — события: [["view", "entry"], ["s25"], ["phone", "1234"], …]
 *        view со значением entry — первая страница визита: по ним считаются визиты.
 */
final class Batch
{
    /** События счётчика. Свои события — латиница, цифры и _, до 32 символов. */
    public const BUILT_IN = ['view', 's25', 's50', 's75', 's100', 'time', 'phone', 'email', 'messenger', 'download', 'form'];
    public const TIME_STEPS = ['0', '10', '30', '60', '120', '180', '300', '600', '1200', '1800'];
    public const MESSENGERS = ['telegram', 'whatsapp', 'viber', 'vk', 'max', 'other'];

    public string $page = '/';
    public string $referrer = '';
    public bool $inner = false;
    /** @var list<string> */
    public array $utm = ['', '', '', '', ''];
    public bool $adClick = false;
    public string $key = '';
    public string $method = 'b';
    public bool $webdriver = false;
    /** @var list<array{0: string, 1: string}> */
    public array $events = [];
    /** В отправке было больше событий, чем разрешено; лишние отброшены. */
    public bool $capped = false;

    /** @param array<mixed> $data */
    public static function fromArray(array $data, int $maxEvents, bool $customEvents): self
    {
        $b = new self();

        $page = is_string($data['p'] ?? null) ? Text::mask(Text::clean($data['p'], 255)) : '';
        $b->page = ($page !== '' && $page[0] === '/') ? $page : '/';

        $ref = is_string($data['r'] ?? null) ? strtolower(Text::clean($data['r'], 100)) : '';
        $ref = preg_replace('/^www\./', '', $ref) ?? '';
        $b->referrer = preg_match('/^[a-z0-9.-]+$/', $ref) ? $ref : '';

        $b->inner = !empty($data['i']);
        $b->adClick = !empty($data['a']);
        $b->webdriver = !empty($data['wd']);
        $b->method = ($data['m'] ?? '') === 'f' ? 'f' : 'b';
        $b->key = is_string($data['k'] ?? null) ? Text::clean($data['k'], 64) : '';

        if (isset($data['u']) && is_array($data['u'])) {
            for ($i = 0; $i < 5; $i++) {
                $value = $data['u'][$i] ?? '';
                // Номера кампаний и объявлений остаются; для рассылок длинные номера скрывает Receiver.
                $b->utm[$i] = is_string($value) ? Text::mask(Text::clean($value, 100), true) : '';
            }
        }

        $events = isset($data['e']) && is_array($data['e']) ? array_values($data['e']) : [];
        if (count($events) > $maxEvents) {
            $b->capped = true;
            $events = array_slice($events, 0, $maxEvents);
        }
        foreach ($events as $item) {
            $event = self::event($item, $customEvents);
            if ($event !== null) {
                $b->events[] = $event;
            }
        }

        return $b;
    }

    /**
     * @param mixed $item
     * @return array{0: string, 1: string}|null
     */
    private static function event($item, bool $customEvents): ?array
    {
        if (!is_array($item) || !isset($item[0]) || !is_string($item[0])) {
            return null;
        }
        $name = $item[0];
        $raw = $item[1] ?? '';
        $value = (is_string($raw) || is_int($raw)) ? Text::clean((string) $raw, 100) : '';
        if (!in_array($name, ['phone', 'time', 'messenger'], true)) {
            $value = Text::mask($value); // имена файлов, форм и свои значения — без личных данных
        }

        switch ($name) {
            case 'view':
                return [$name, $value === 'entry' ? 'entry' : ''];
            case 's25':
            case 's50':
            case 's75':
            case 's100':
            case 'email':
                return [$name, ''];
            case 'time':
                return in_array($value, self::TIME_STEPS, true) ? [$name, $value] : null;
            case 'phone':
                // Только последние 4 цифры номера: чтобы различать номера сайта, а не хранить их целиком.
                return [$name, preg_match('/^\d{1,4}$/', $value) ? $value : ''];
            case 'messenger':
                return [$name, in_array($value, self::MESSENGERS, true) ? $value : 'other'];
            case 'download':
                return [$name, $value];
            case 'form':
                return [$name, Text::cut($value, 50)];
        }

        if ($customEvents && preg_match('/^[a-z][a-z0-9_]{0,31}$/', $name)) {
            return [$name, $value];
        }
        return null;
    }
}
