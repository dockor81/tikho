<?php
declare(strict_types=1);

use function Tikho\Tests\moment;
use function Tikho\Tests\same;
use function Tikho\Tests\stores;

return [
    'отметка «раз в сутки» ставится одним запросом и только один раз' => function (): void {
        foreach (stores() as $driver => $store) {
            $day = intdiv(moment(0, 0, 25), 86400) * 86400;
            same(true, $store->addIntakeOnce($day, 'cleanup'), "$driver: первая отправка ставит отметку");
            same(false, $store->addIntakeOnce($day, 'cleanup'), "$driver: следующие — нет");
            same(1, $store->intakeCount($day, 'cleanup'), "$driver: в учёте приёма одна отметка");
            same(true, $store->addIntakeOnce($day + 86400, 'cleanup'), "$driver: на следующий день — снова");
        }
    },
];
