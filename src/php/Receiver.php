<?php
declare(strict_types=1);

namespace Tikho;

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
 *   limit     — превышен лимит событий в час на сайт (защита от накрутки);
 *   dberr     — ошибка записи в базу.
 *
 * Отправки с верным проверочным ключом учитываются с приставкой test: (test:in, test:ok, test:ev…),
 * чтобы проверка не смешивалась с рабочими цифрами и удалялась вместе с проверочными данными.
 */
final class Receiver
{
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

        if ($batch->webdriver) {
            $counts['wd'] = 1;
            $counts['wdp:' . Text::cut($batch->page, 150)] = 1;
            return 204;
        }

        $test = $config->isTestKey($batch->key);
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
        $limit = $config->maxPerHour();
        if ($limit > 0) {
            try {
                $already = $this->store->intakeCount($hour, 'ev');
            } catch (\Throwable $e) {
                $already = 0;
            }
            if ($already + $events > $limit) {
                $counts['limit'] = 1;
                return 429;
            }
        }

        try {
            $this->store->addHits($this->rows($batch, $userAgent, $hour, $test));
        } catch (\Throwable $e) {
            $counts['dberr'] = 1;
            return 500;
        }
        $counts['ok'] = 1;
        $counts['ev'] = $events;
        $counts['via_' . $batch->method] = 1;
        return 204;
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
        $base = [
            'hr' => $hour,
            'page' => $batch->page,
            'ch' => $channel,
            'src' => in_array($channel, [Channel::DIRECT, Channel::INTERNAL], true) ? '' : $batch->referrer,
            'us' => $batch->utm[0],
            'um' => $batch->utm[1],
            'uc' => $batch->utm[2],
            'uco' => $batch->utm[3],
            'ut' => $batch->utm[4],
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
