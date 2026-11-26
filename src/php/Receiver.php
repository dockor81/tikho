<?php
declare(strict_types=1);

namespace Tikho;

defined('TIKHO_CORE') || exit;

/**
 * Приём отправок со страниц. Не зависит от WordPress и веб-сервера:
 * оболочка передаёт тело запроса и два заголовка, а получает HTTP-код ответа.
 *
 * Что не сохраняется никогда: IP-адрес, строка браузера, cookie, точное время, параметры адреса.
 *
 * Ключи учёта приёма (таблица intake):
 *   in        — пришло отправок;
 *   ok        — записано отправок;
 *   ev        — записано событий;
 *   via_b, via_f — способ отправки записанных: sendBeacon или запасной fetch;
 *   bot:имя   — отсеян робот по строке браузера;
 *   wd, wdp:страница — автоматический браузер (navigator.webdriver);
 *   off       — приём выключен;
 *   notest    — режим проверки, а ключа нет или он неверный;
 *   body      — пустое или слишком большое тело;
 *   origin    — отправка с чужого сайта;
 *   ua0       — нет строки браузера;
 *   json      — тело не разобрать;
 *   noev      — ни одного допустимого события;
 *   cap       — событий в отправке больше лимита, лишние отброшены (отправка записана);
 *   rows      — создано новых строк счётчиков;
 *   limit     — событий, сведённых в «(другое)»: потолок новых строк в час исчерпан (защита от накрутки);
 *   dberr     — ошибка записи в базу.
 *
 * Отправки с верным проверочным ключом учитываются с приставкой test: (test:in, test:ok, test:ev…),
 * чтобы проверка не смешивалась с рабочими цифрами и удалялась вместе с проверочными данными.
 *
 * Защита от накрутки без IP-адресов:
 *   — потолок новых строк в час (max_new_rows): повторы уже известных строк считаются всегда, поэтому
 *     настоящие посетители не теряются, а новые значения сверх потолка сводятся в «(другое)»;
 *   — не больше DYNAMIC_KEYS разных имён роботов (bot:…) и страниц автоматических браузеров (wdp:…) в час,
 *     остальные — в bot:other и wdp:other.
 */
final class Receiver
{
    /** Сколько разных bot:… и wdp:… учитывается за час. */
    public const DYNAMIC_KEYS = 20;
    /** Значение, в которое сводятся новые строки сверх потолка. */
    public const OTHER = '(другое)';
    /** События с короткими постоянными значениями — их значения не сводятся (вход, прокрутка, время, мессенджер). */
    private const KEEP_VALUE = ['view', 's25', 's50', 's75', 's100', 'time', 'email', 'messenger'];

    private Config $config;
    private Store $store;

    public function __construct(Config $config, Store $store)
    {
        $this->config = $config;
        $this->store = $store;
    }

    /**
     * @param string $body тело запроса
     * @param string $userAgent заголовок User-Agent: нужен только для проверки и сразу отбрасывается
     * @param string $origin заголовок Origin (или Referer), может быть пустым
     * @param int $now текущее время, секунды Unix
     * @return int HTTP-код ответа
     */
    public function handle(string $body, string $userAgent, string $origin, int $now): int
    {
        $hour = intdiv($now, 3600) * 3600;
        $counts = ['in' => 1];
        $test = false;
        $status = $this->process($body, $userAgent, $origin, $hour, $counts, $test);
        $counts = $this->capDynamicKeys($hour, $counts);
        if ($test) {
            $prefixed = [];
            foreach ($counts as $key => $n) {
                $prefixed['test:' . $key] = $n;
            }
            $counts = $prefixed;
        }
        try {
            $this->store->addIntake($hour, $counts);
        } catch (\Throwable $e) {
            // Учёт приёма не должен ломать ответ странице.
        }
        return $status;
    }

    /** Удаляет данные старше срока хранения. Вызывать раз в сутки. */
    public function cleanup(int $now): int
    {
        $before = intdiv($now, 3600) * 3600 - $this->config->retentionDays() * 86400;
        return $this->store->purge($before);
    }

    /**
     * @param array<string, int> $counts
     * @param bool $test станет true, если у отправки верный проверочный ключ
     */
    private function process(string $body, string $userAgent, string $origin, int $hour, array &$counts, bool &$test): int
    {
        $config = $this->config;

        if ($config->mode() === Config::MODE_OFF) {
            $counts['off'] = 1;
            return 204;
        }
        if ($body === '' || strlen($body) > $config->maxBody()) {
            $counts['body'] = 1;
            return 400;
        }
        if (!$this->originAllowed($origin)) {
            $counts['origin'] = 1;
            return 403;
        }
        if (trim($userAgent) === '') {
            $counts['ua0'] = 1;
            return 400;
        }
        $bot = Agent::bot($userAgent, $config->bots());
        if ($bot !== null) {
            $counts['bot:' . $bot] = 1;
            return 204;
        }

        $data = json_decode($body, true);
        if (!is_array($data)) {
            $counts['json'] = 1;
            return 400;
        }
        $batch = Batch::fromArray($data, $config->maxEvents(), $config->customEvents());

        $test = $config->isTestKey($batch->key);
        // Автоматический браузер считается только как проверка — с верным ключом.
        // Без ключа или с неверным он в цифры не попадает.
        if ($batch->webdriver && !$test) {
            $counts['wd'] = 1;
            $counts['wdp:' . Text::cut($batch->page, 150)] = 1;
            return 204;
        }
        if ($config->mode() === Config::MODE_TEST && !$test) {
            $counts['notest'] = 1;
            return 403;
        }
        if ($batch->capped) {
            $counts['cap'] = 1;
        }
        if ($batch->events === []) {
            $counts['noev'] = 1;
            return 400;
        }

        $events = count($batch->events);
        try {
            [$rows, $created, $collapsed] = $this->applyRowBudget($hour, $this->rows($batch, $userAgent, $hour, $test));
            $this->store->addHits($rows);
        } catch (\Throwable $e) {
            $counts['dberr'] = 1;
            return 500;
        }
        if ($created > 0) {
            $counts['rows'] = $created;
        }
        if ($collapsed > 0) {
            $counts['limit'] = $collapsed;
        }
        $counts['ok'] = 1;
        $counts['ev'] = $events;
        $counts['via_' . $batch->method] = 1;
        return 204;
    }

    /**
     * Потолок новых строк в час: известные строки проходят всегда, новые — пока есть место,
     * остальные сводятся в «(другое)» (и считаются в учёте приёма как limit).
     *
     * @param list<array<string, int|string>> $rows
     * @return array{0: list<array<string, int|string>>, 1: int, 2: int} строки, создано новых, сведено событий
     */
    private function applyRowBudget(int $hour, array $rows): array
    {
        $budget = $this->config->maxNewRows();
        if ($budget <= 0 || $rows === []) {
            return [$rows, 0, 0];
        }
        $keys = array_map([Row::class, 'key'], $rows);
        $existing = array_flip($this->store->existingKeys(array_values(array_unique($keys))));
        $used = $this->store->intakeCount($hour, 'rows');
        $created = 0;
        $collapsed = 0;
        $out = [];
        foreach ($rows as $i => $row) {
            if (isset($existing[$keys[$i]])) {
                $out[] = $row;
            } elseif ($used + $created < $budget) {
                $created++;
                $out[] = $row;
            } else {
                $collapsed += (int) $row['n'];
                $out[] = self::collapse($row);
            }
        }
        return [$out, $created, $collapsed];
    }

    /**
     * Строка сверх потолка: всё, что накрутчик может менять бесконечно, — в «(другое)».
     * Канал и вид события остаются: по ним видно, что сведено.
     *
     * @param array<string, int|string> $row
     * @return array<string, int|string>
     */
    private static function collapse(array $row): array
    {
        foreach (['page', 'src', 'us', 'um', 'uc', 'uco', 'ut', 'dev', 'os', 'br'] as $column) {
            $row[$column] = self::OTHER;
        }
        if (!in_array($row['ev'], Batch::BUILT_IN, true)) {
            $row['ev'] = self::OTHER;
        }
        if (!in_array($row['ev'], self::KEEP_VALUE, true)) {
            $row['val'] = self::OTHER;
        }
        return $row;
    }

    /**
     * Имена роботов и страницы автоматических браузеров приходят из запроса — их число за час ограничено.
     *
     * @param array<string, int> $counts
     * @return array<string, int>
     */
    private function capDynamicKeys(int $hour, array $counts): array
    {
        $out = [];
        foreach ($counts as $key => $n) {
            foreach (['bot:', 'wdp:'] as $prefix) {
                if (strpos((string) $key, $prefix) === 0 && $key !== $prefix . 'other') {
                    try {
                        if ($this->store->intakeCount($hour, (string) $key) === 0
                            && $this->store->intakeKeysCount($hour, $prefix) >= self::DYNAMIC_KEYS) {
                            $key = $prefix . 'other';
                        }
                    } catch (\Throwable $e) {
                        $key = $prefix . 'other';
                    }
                }
            }
            $out[$key] = ($out[$key] ?? 0) + $n;
        }
        return $out;
    }

    private function originAllowed(string $origin): bool
    {
        $allowed = $this->config->allowedHosts();
        if ($allowed === [] || $origin === '') {
            return true;
        }
        $host = parse_url($origin, PHP_URL_HOST);
        if (!is_string($host)) {
            return false;
        }
        $host = preg_replace('/^www\./', '', strtolower($host));
        return in_array($host, $allowed, true);
    }

    /**
     * Строки счётчиков для отправки. Одинаковые события складываются сразу.
     *
     * @return list<array<string, int|string>>
     */
    private function rows(Batch $batch, string $userAgent, int $hour, bool $test): array
    {
        $channel = Channel::detect($batch->utm, $batch->referrer, $batch->inner, $batch->adClick);
        $utm = $batch->utm;
        if ($channel === Channel::EMAIL) {
            // В метках рассылок длинный номер — обычно ID подписчика, а не номер кампании.
            $utm = array_map(static function (string $value): string {
                return Text::mask($value);
            }, $utm);
        }
        $base = [
            'hr' => $hour,
            'page' => $batch->page,
            'ch' => $channel,
            'src' => in_array($channel, [Channel::DIRECT, Channel::INTERNAL], true) ? '' : $batch->referrer,
            'us' => $utm[0],
            'um' => $utm[1],
            'uc' => $utm[2],
            'uco' => $utm[3],
            'ut' => $utm[4],
            'dev' => Agent::device($userAgent),
            'os' => Agent::os($userAgent),
            'br' => Agent::browser($userAgent),
            'test' => $test ? 1 : 0,
        ];
        $rows = [];
        foreach ($batch->events as [$event, $value]) {
            $row = $base;
            $row['ev'] = $event;
            $row['val'] = $value;
            $key = implode("\x1F", array_map('strval', $row));
            if (isset($rows[$key])) {
                $rows[$key]['n']++;
            } else {
                $row['n'] = 1;
                $rows[$key] = $row;
            }
        }
        return array_values($rows);
    }
}
