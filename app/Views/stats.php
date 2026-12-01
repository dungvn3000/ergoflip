<?php
/**
 * @var array  $s       stats from Game::stats() (settled games only)
 * @var string $network
 */
$erg = static fn (int $nano): string => rtrim(rtrim(number_format($nano / 1e9, 4, '.', ','), '0'), '.');
$explorer = static fn (string $kind, string $id): string => $network === 'testnet'
    ? "https://testnet.ergoplatform.com/en/$kind/$id"
    : "https://ergexplorer.com/$kind/$id";
$short = static fn (string $a): string => strlen($a) > 14 ? substr($a, 0, 6) . '…' . substr($a, -4) : $a;
$pct = static fn (int $part, int $all): string => $all ? number_format(100 * $part / $all, 1) . '%' : '–';
$heads = $s['coin']['HEAD'];
$tails = $s['coin']['TAIL'];
$maxDay = max(1, ...array_values($s['daily']));
?>
<!doctype html>
<html lang="en" data-theme="retro">
<head>
    <?= view('_head', [
        'title'       => 'ErgoFlip stats — games, wins and coin fairness',
        'description' => 'Live ErgoFlip numbers: games played, ERG wagered, player win rate, how often the coin lands HEAD or TAIL, and the latest games with their transactions.',
        'path'        => 'stats',
    ]) ?>
</head>
<body class="min-h-screen bg-base-200">
<main class="max-w-3xl mx-auto p-4 space-y-6">
    <header class="flex flex-wrap items-center justify-between gap-x-6 gap-y-3 pt-2">
        <a href="<?= site_url('/') ?>" class="font-pixel text-lg sm:text-2xl flex items-center gap-3 tracking-tight">
            <img src="<?= base_url('img/coin-head.png') ?>" alt="" class="w-8 h-8"> ERGOFLIP
        </a>
        <a class="pixel-btn btn btn-sm btn-primary" href="<?= site_url('/') ?>"><?= icon('player-play', 'w-4 h-4') ?> PLAY</a>
    </header>

    <section class="pixel-box bg-base-100 p-6 space-y-4">
        <h1 class="font-pixel text-base sm:text-lg">STATS</h1>
        <div class="grid grid-cols-2 sm:grid-cols-3 gap-3">
            <?php foreach ([
                ['Games played', number_format($s['games'])],
                ['ERG wagered', $erg($s['wagered'])],
                ['Players', number_format($s['players'])],
                ['Player win rate', $pct($s['playerWins'], $s['games'])],
                ['Biggest win', $s['biggestWin'] ? $erg($s['biggestWin']) . ' ERG' : '–'],
                ['House result', ($s['houseNet'] >= 0 ? '+' : '−') . $erg(abs($s['houseNet'])) . ' ERG'],
            ] as [$label, $value]): ?>
                <div class="border-4 border-base-content p-3">
                    <div class="uppercase opacity-70"><?= esc($label) ?></div>
                    <div class="font-pixel text-sm sm:text-base mt-2"><?= esc($value) ?></div>
                </div>
            <?php endforeach ?>
        </div>
        <p class="text-lg opacity-70">Settled games only, from the server's game records. Updated <?= esc(substr($s['updated'], 0, 16)) ?> UTC (refreshed every minute).</p>
    </section>

    <section class="pixel-box bg-base-100 p-6 space-y-3">
        <h2 class="font-pixel text-sm">COIN FAIRNESS</h2>
        <p class="text-xl">How the house's coin landed. A fair coin tends to 50 / 50 as games add up.</p>
        <?php if ($s['games']): ?>
            <div class="flex gap-[2px] h-12 border-4 border-base-content" role="img" aria-label="HEAD <?= $heads ?> games, TAIL <?= $tails ?> games">
                <?php foreach (['HEAD' => [$heads, 'c-head'], 'TAIL' => [$tails, 'c-tail']] as $side => [$n, $cls]): if (! $n) continue; ?>
                    <div class="<?= $cls ?> flex items-center justify-center text-white font-pixel text-[0.6rem] overflow-hidden" style="width: <?= 100 * $n / $s['games'] ?>%">
                        <?= $side ?> <?= $pct($n, $s['games']) ?>
                    </div>
                <?php endforeach ?>
            </div>
            <div class="flex justify-between text-lg">
                <span><span class="inline-block w-3 h-3 c-head align-middle"></span> HEAD: <?= number_format($heads) ?> games</span>
                <span><span class="inline-block w-3 h-3 c-tail align-middle"></span> TAIL: <?= number_format($tails) ?> games</span>
            </div>
        <?php else: ?>
            <p class="text-xl opacity-70">No settled games yet.</p>
        <?php endif ?>
    </section>

    <section class="pixel-box bg-base-100 p-6 space-y-3">
        <h2 class="font-pixel text-sm">GAMES PER DAY</h2>
        <p class="text-lg opacity-70">Last 14 days, UTC. Hover a bar for its count.</p>
        <div class="flex items-end gap-[2px] h-40 border-b-2 border-base-content/40 pt-8">
            <?php foreach ($s['daily'] as $day => $n): ?>
                <div class="bar" tabindex="0" aria-label="<?= esc($day) ?>: <?= $n ?> games">
                    <span class="tip pixel-box bg-base-100 px-2 py-1 text-base"><?= esc(substr($day, 5)) ?>: <?= $n ?> game<?= $n === 1 ? '' : 's' ?></span>
                    <i style="height: <?= $n ? max(2, 100 * $n / $maxDay) : 0 ?>%"></i>
                </div>
            <?php endforeach ?>
        </div>
        <div class="flex justify-between text-base opacity-70">
            <span><?= esc(substr(array_key_first($s['daily']), 5)) ?></span>
            <span>peak <?= max($s['daily']) ?> / day</span>
            <span><?= esc(substr(array_key_last($s['daily']), 5)) ?></span>
        </div>
        <details class="text-lg">
            <summary class="cursor-pointer">Show as a table</summary>
            <table class="table text-lg mt-2">
                <thead class="uppercase text-base"><tr><th>Day</th><th>Games</th></tr></thead>
                <tbody><?php foreach ($s['daily'] as $day => $n): ?><tr><td><?= esc($day) ?></td><td><?= $n ?></td></tr><?php endforeach ?></tbody>
            </table>
        </details>
    </section>

    <section class="pixel-box bg-base-100 p-6">
        <h2 class="font-pixel text-sm mb-3">LATEST GAMES</h2>
        <?php if ($s['recent']): ?>
            <div class="overflow-x-auto">
                <table class="table text-lg">
                    <thead class="text-base uppercase"><tr><th>When (UTC)</th><th>Player</th><th>Pick</th><th>Coin</th><th>Bet</th><th>Result</th><th>Proof</th></tr></thead>
                    <tbody>
                    <?php foreach ($s['recent'] as $g): ?>
                        <tr>
                            <td><?= esc(substr(str_replace('T', ' ', (string) $g['at']), 0, 16)) ?></td>
                            <td><a class="link font-mono text-sm" href="<?= esc($explorer('addresses', $g['player'])) ?>" target="_blank" rel="noopener"><?= esc($short($g['player'])) ?></a></td>
                            <td><?= esc($g['choice']) ?></td>
                            <td><?= esc($g['coin']) ?></td>
                            <td><?= esc($erg($g['bet'])) ?></td>
                            <td><span class="font-pixel text-[0.6rem] px-2 py-1 border-2 <?= $g['won'] ? 'border-success text-success' : 'border-error text-error' ?>"><?= $g['won'] ? 'PLAYER' : 'HOUSE' ?></span></td>
                            <td class="space-x-2">
                                <?php if ($g['gameTx']): ?><a class="link" href="<?= esc($explorer('transactions', $g['gameTx'])) ?>" target="_blank" rel="noopener">game</a><?php endif ?>
                                <?php if ($g['payTx']): ?><a class="link" href="<?= esc($explorer('transactions', $g['payTx'])) ?>" target="_blank" rel="noopener"><?= $g['won'] ? 'claim' : 'payout' ?></a>
                                <?php elseif ($g['won']): ?><span class="opacity-60">unclaimed</span><?php endif ?>
                            </td>
                        </tr>
                    <?php endforeach ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <p class="text-xl opacity-70">No settled games yet.</p>
        <?php endif ?>
    </section>
    <?= view('_footer') ?>
</main>
</body>
</html>
