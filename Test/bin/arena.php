<?php

declare(strict_types=1);

use Kanboard\Plugin\StreetDeal\Engine\Difficulty;
use Kanboard\Plugin\StreetDeal\Engine\Pack;
use Kanboard\Plugin\StreetDeal\Test\Support\Bots;

$root = dirname(__DIR__, 2);
spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = 'Kanboard\\Plugin\\StreetDeal\\';
    if (str_starts_with($class, $prefix)) {
        require $root . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

$options = getopt('', ['diff:', 'runs:'], $nextArgument);
$diff = $options['diff'] ?? 'classic';
$runs = filter_var($options['runs'] ?? '300', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($nextArgument !== $argc || !in_array($diff, ['classic', 'fair'], true) || $runs === false) {
    fwrite(STDERR, "Usage: php Test/bin/arena.php [--diff classic|fair] [--runs positive-integer]\n");
    exit(1);
}

$pack = Pack::load('city');
$money = static fn (int $score): string => ($score < 0 ? '-' : '') . $pack->currency . number_format(abs($score));
printf("Ruleset %s, difficulty %s\n", $pack->ruleset, $diff);
printf("%-12s %6s %6s %6s %12s %12s %12s %12s\n", 'Bot', 'Runs', 'Dead', 'In red', 'P10', 'Median', 'P90', 'Best');
foreach (Bots::arena($pack, Difficulty::get($diff), $runs) as $bot => $row) {
    printf(
        "%-12s %6d %6d %6d %12s %12s %12s %12s\n",
        $bot,
        $row['runs'],
        $row['dead'],
        $row['inRed'],
        $money($row['p10']),
        $money($row['median']),
        $money($row['p90']),
        $money($row['best']),
    );
}
