<?php
/**
 * @var string $script    GAME_SCRIPT source
 * @var array  $contract  ['ergoTree', 'address']
 * @var string $network
 * @var string $minBet    in ERG
 * @var string $maxBet    in ERG
 * @var string $fee       in ERG
 */
$explorer = static fn (string $kind, string $id): string => $network === 'testnet'
    ? "https://testnet.ergoplatform.com/en/$kind/$id"
    : "https://ergexplorer.com/$kind/$id";
?>
<!doctype html>
<html lang="en" data-theme="retro">
<head>
    <?= view('_head', [
        'title'       => 'How ErgoFlip works — fair coin flip contract on Ergo',
        'description' => 'How ErgoFlip keeps a coin flip fair: commit-reveal, one ErgoScript box for both bets, a house that signs before you pick, and Nautilus signing. Rules, fees and full contract.',
        'path'        => 'how-it-works',
        'jsonld'      => [
            '@type'       => 'TechArticle',
            'headline'    => 'How ErgoFlip works',
            'description' => 'Commit-reveal coin flip on Ergo with a one-box ErgoScript contract and pre-signed house bets.',
            'url'         => site_url('how-it-works'),
            'image'       => base_url('img/og-banner.jpg'),
            'about'       => 'Ergo blockchain smart contract coin flip',
        ],
    ]) ?>
</head>
<body class="min-h-screen bg-base-200">
<main class="max-w-3xl mx-auto p-4 space-y-6">
    <header class="flex items-center justify-between gap-2 pt-2">
        <a href="<?= site_url('/') ?>" class="font-pixel text-lg sm:text-2xl flex items-center gap-3 tracking-tight">
            <img src="<?= base_url('img/coin-head.png') ?>" alt="" class="w-8 h-8"> ERGOFLIP
        </a>
        <a class="pixel-btn btn btn-sm btn-primary" href="<?= site_url('/') ?>"><?= icon('player-play', 'w-4 h-4') ?> PLAY</a>
    </header>

    <section class="pixel-box bg-base-100 p-6 space-y-4">
        <h1 class="font-pixel text-base sm:text-lg">HOW IT WORKS</h1>
        <p class="text-xl">ErgoFlip is a coin flip against the house on the Ergo blockchain. You and the house each put the same bet into
            <strong>one box</strong> locked by a smart contract. Guess the side right and the box is yours; guess wrong and it goes to the house.
            The server never holds your funds, and neither side can cheat.</p>
        <div class="grid grid-cols-3 items-center text-center gap-2 py-2">
            <div><img src="<?= base_url('img/coin-head.png') ?>" alt="" class="w-16 h-16 mx-auto"><div class="font-pixel text-[0.6rem] mt-2">YOUR BET</div></div>
            <div class="font-pixel text-xs">+ HOUSE BET<br>↓<br>ONE BOX</div>
            <div><img src="<?= base_url('img/coin-tail.png') ?>" alt="" class="w-16 h-16 mx-auto"><div class="font-pixel text-[0.6rem] mt-2">WINNER TAKES ALL</div></div>
        </div>
    </section>

    <section class="pixel-box bg-base-100 p-6 space-y-4">
        <h2 class="font-pixel text-sm">THE COIN</h2>
        <div class="grid grid-cols-2 gap-4 text-center">
            <div><img src="<?= base_url('img/coin-head.png') ?>" alt="HEAD side of the coin: the Ergo Σ logo" class="w-24 h-24 mx-auto">
                <div class="font-pixel text-xs mt-2">HEAD</div>
                <div class="text-xl">The Ergo <strong>Σ</strong> logo</div>
                <div class="opacity-70">on chain: R4 = <code class="text-base">1</code></div></div>
            <div><img src="<?= base_url('img/coin-tail.png') ?>" alt="TAIL side of the coin: the word ERG" class="w-24 h-24 mx-auto">
                <div class="font-pixel text-xs mt-2">TAIL</div>
                <div class="text-xl">The word <strong>ERG</strong></div>
                <div class="opacity-70">on chain: R4 = <code class="text-base">0</code></div></div>
        </div>
        <p class="text-xl">In the game box, R4 is one byte: <code class="text-base">1</code> for HEAD, <code class="text-base">0</code> for TAIL
            The explorer shows it as <code class="text-base">1</code> / <code class="text-base">0</code>; the raw register is <code class="text-base">0201</code> / <code class="text-base">0200</code> (type Byte + value).</p>
    </section>

    <section class="pixel-box bg-base-100 p-6 space-y-4">
        <h2 class="font-pixel text-sm">STEP BY STEP</h2>
        <ol class="space-y-4 text-xl">
            <li class="flex gap-4"><span class="font-pixel text-sm shrink-0">1</span>
                <div><strong>Connect Nautilus.</strong> Your wallet stays in your browser; the game only asks it to sign.</div></li>
            <li class="flex gap-4"><span class="font-pixel text-sm shrink-0">2</span>
                <div><strong>New game.</strong> The house picks a random side and a random 128-bit secret, and shows you only the commitment
                    <code class="text-base">blake2b256(secret ++ side)</code>. It builds the game transaction twice, once for each side you could pick,
                    and <strong>signs its own bet in both</strong> before you choose.</div></li>
            <li class="flex gap-4"><span class="font-pixel text-sm shrink-0">3</span>
                <div><strong>Pick HEAD or TAIL.</strong> Nautilus signs only your inputs of that version and sends it. That single transaction
                    puts both bets in one game box: <code class="text-base">2 × bet</code>, with R4 = your pick (HEAD = 1, TAIL = 0), R5 = the commitment,
                    R6 = the house key, R7 = your key.</div></li>
            <li class="flex gap-4"><span class="font-pixel text-sm shrink-0">4</span>
                <div><strong>Wait for a block</strong> (usually about 2 minutes). The house reveals only once the game box is confirmed.</div></li>
            <li class="flex gap-4"><span class="font-pixel text-sm shrink-0">5</span>
                <div><strong>Result.</strong> If your pick equals the house side, you win: the house hands you the secret and you press
                    <span class="font-pixel text-xs">CLAIM PRIZE</span> whenever you like. Otherwise the house takes the box by revealing the secret on chain.</div></li>
        </ol>
    </section>

    <section class="pixel-box bg-base-100 p-6 space-y-4">
        <h2 class="font-pixel text-sm">WHY IT IS FAIR</h2>
        <ul class="space-y-3 text-xl list-none">
            <li class="flex gap-2"><?= icon('chevron-right', 'w-5 h-5 mt-1') ?><span><strong>The house cannot change its side.</strong> The commitment is fixed before you pick, and the contract only opens the box when the revealed secret + side match it. The side must be HEAD or TAIL, so the house cannot commit to something nobody can match.</span></li>
            <li class="flex gap-2"><?= icon('chevron-right', 'w-5 h-5 mt-1') ?><span><strong>The house cannot skip games it would lose, once your game is in a block.</strong> It signed its bet in both versions before knowing your pick. Before that block, see the known gap under Good to know.</span></li>
            <li class="flex gap-2"><?= icon('chevron-right', 'w-5 h-5 mt-1') ?><span><strong>You cannot see the side early.</strong> You only get the hash; guessing a 128-bit secret is not possible.</span></li>
            <li class="flex gap-2"><?= icon('chevron-right', 'w-5 h-5 mt-1') ?><span><strong>You cannot switch your pick.</strong> Both versions spend the same boxes, so only one can ever confirm, and the house reveals only after it is in a block.</span></li>
            <li class="flex gap-2"><?= icon('chevron-right', 'w-5 h-5 mt-1') ?><span><strong>Nobody can change the stakes.</strong> Every signature covers the whole transaction: change an amount and the other side's signature no longer holds.</span></li>
            <li class="flex gap-2"><?= icon('chevron-right', 'w-5 h-5 mt-1') ?><span><strong>Your browser double-checks.</strong> Before you sign, the page verifies both offers: the game box uses the published contract, holds 2 × the bet and the commitment you were shown, records your pick and pays a win to your own key, and you pay exactly the bet + the network fee with all your tokens coming back. If anything differs, it refuses to sign. Nautilus' transaction preview remains the final check.</span></li>
        </ul>
    </section>

    <section class="pixel-box bg-base-100 p-6 space-y-4">
        <h2 class="font-pixel text-sm">THE CONTRACT</h2>
        <p class="text-xl">Every game box is locked by this ErgoScript. Compile it to get the ergoTree, and compare it with the game box on the explorer.</p>
        <pre class="bg-base-200 border-4 border-base-content p-3 overflow-x-auto font-mono text-sm leading-snug"><?= esc($script) ?></pre>
        <div class="break-all">
            <div class="uppercase opacity-70">P2S address</div>
            <a class="link font-mono text-sm" href="<?= esc($explorer('addresses', $contract['address']), 'attr') ?>" target="_blank" rel="noopener"><?= esc($contract['address']) ?></a>
        </div>
        <div class="break-all">
            <div class="uppercase opacity-70">ergoTree</div>
            <div class="font-mono text-xs"><?= esc($contract['ergoTree']) ?></div>
        </div>
        <p class="text-xl">The whole game is open source: the contract, the house's offer builder, the checks your browser runs before Nautilus signs, and the server.
            <a class="link inline-flex items-center gap-1" href="https://github.com/dungvn3000/ergoflip" target="_blank" rel="noopener"><?= icon('brand-github', 'w-5 h-5') ?>Read the code on GitHub</a>.</p>
    </section>

    <section class="pixel-box bg-base-100 p-6 space-y-3">
        <h2 class="font-pixel text-sm">BETS AND FEES</h2>
        <div class="grid sm:grid-cols-2 gap-3 text-xl">
            <div class="border-4 border-base-content p-3"><div class="uppercase opacity-70">Bet</div><?= esc($minBet) ?> – <?= esc($maxBet) ?> ERG</div>
            <div class="border-4 border-base-content p-3"><div class="uppercase opacity-70">Network fee</div><?= esc($fee) ?> ERG per transaction</div>
            <div class="border-4 border-base-content p-3"><div class="uppercase opacity-70">If you win</div>you get 2 × bet − <?= esc($fee) ?> ERG (claim fee), net +bet − 2 × fee</div>
            <div class="border-4 border-base-content p-3"><div class="uppercase opacity-70">If you lose</div>you lose your bet + the <?= esc($fee) ?> ERG fee of your transaction</div>
        </div>
        <p class="text-lg opacity-80">The house takes no cut: over many games you break even, minus network fees.</p>
    </section>

    <section class="pixel-box bg-base-100 p-6 space-y-3">
        <h2 class="font-pixel text-sm">GOOD TO KNOW</h2>
        <ul class="space-y-3 text-xl list-none">
            <li class="flex gap-2"><?= icon('chevron-right', 'w-5 h-5 mt-1') ?><span><strong>No timeout.</strong> The contract has no deadline: a box nobody claims stays on chain until Ergo's storage rent eventually collects it (after about four years). There is no rush to claim, but do claim.</span></li>
            <li class="flex gap-2"><?= icon('chevron-right', 'w-5 h-5 mt-1') ?><span><strong>Your wins follow your wallet.</strong> Connect the same Nautilus wallet on any device or browser and every unclaimed win shows up with its <span class="font-pixel text-xs">CLAIM PRIZE</span> button, even if you closed the page while waiting.</span></li>
            <li class="flex gap-2"><?= icon('chevron-right', 'w-5 h-5 mt-1') ?><span><strong>A demo, with one known gap.</strong> ErgoFlip is a demo of ErgoScript, not a casino, so the contract above is kept as simple as possible. That leaves one gap: while your game transaction waits in the mempool (about 2 minutes), your pick is visible; the house knows its side and could race a transaction spending its own stake to cancel only the games it would lose. Nobody loses funds this way, but the odds would stop being 50/50, and any attempt shows on the explorer. Closing it would make the contract much bigger (a second commitment, a reveal step and a timeout), so it is deliberately not fixed: <strong>only play with small amounts</strong>. <a class="link" href="https://github.com/dungvn3000/ergoflip#front-running-a-lesson-in-mev" target="_blank" rel="noopener">Read more</a>.</span></li>
            <li class="flex gap-2"><?= icon('chevron-right', 'w-5 h-5 mt-1') ?><span><strong>Real money.</strong> This runs on Ergo <?= esc($network) ?>. Only bet what you are happy to lose.</span></li>
            <li class="flex gap-2"><?= icon('chevron-right', 'w-5 h-5 mt-1') ?><span><strong>Check it yourself.</strong> Every game in your history links to its transactions on the explorer, and the <em>secret</em> button shows the values to recompute the commitment.</span></li>
        </ul>
    </section>

    <div class="text-center pb-6">
        <a class="pixel-btn btn btn-primary btn-lg" href="<?= site_url('/') ?>"><?= icon('player-play') ?> PLAY NOW</a>
    </div>
    <?= view('_footer') ?>
</main>
</body>
</html>
