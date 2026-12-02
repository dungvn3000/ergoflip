<?php

namespace App\Commands;

use App\Libraries\House;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use ErgoWallet;
use RuntimeException;

/**
 * Splits the house wallet into equal boxes in one transaction (one fee), so concurrent players get offers on different
 * boxes (Game::pickHouseBoxes picks a random box that covers the bet). Boxes of offers made in the last hour are left
 * alone, so players with an open offer are not cut off. With --if-below it only acts when few boxes can still cover
 * the max bet: meant for cron.
 */
class SplitHouse extends BaseCommand
{
    private const KEEP_OFFERS_SECONDS = 3600;

    protected $group       = 'ErgoFlip';
    protected $name        = 'ergoflip:split';
    protected $description = 'Split the house wallet into equal boxes (one transaction, one fee).';
    protected $usage       = 'ergoflip:split [--size <ERG>] [--max-boxes <n>] [--if-below <n>] [--dry-run]';
    protected $options     = [
        '--size'      => 'Box size in ERG (default: GAME_MAX_BET + 0.05). Must cover the max bet.',
        '--max-boxes' => 'At most this many boxes (default 20). The rest stays as one change box.',
        '--if-below'  => 'Only split when fewer than <n> boxes can cover the max bet (for cron).',
        '--dry-run'   => 'Build and sign the transaction, do not send it.',
    ];

    public function run(array $params)
    {
        try {
            $this->split();
        } catch (RuntimeException|\InvalidArgumentException $e) {
            CLI::error($e->getMessage());
            return EXIT_ERROR;
        }
        return EXIT_SUCCESS;
    }

    private function split(): void
    {
        $maxBet = House::maxBet();
        $size = (int) ErgoWallet::toNano((string) (CLI::getOption('size') ?? ErgoWallet::fromNano($maxBet + 50_000_000)));
        // a box must pay any bet alone with a valid change (0 or at least MIN_BOX)
        $covers = fn (int $v) => $v === $maxBet || $v - $maxBet >= House::MIN_BOX;
        if (! $covers($size)) throw new \InvalidArgumentException('--size must cover the max bet (' . ErgoWallet::fromNano($maxBet) . ' ERG) with at least 0.001 ERG change');
        $maxBoxes = (int) (CLI::getOption('max-boxes') ?? 20);

        $house = House::wallet();
        $address = House::address();
        $boxes = array_values(array_filter($house->boxes($address), fn ($b) => empty($b['assets']))); // tokens stay where they are

        $ready = count(array_filter($boxes, fn ($b) => $covers((int) $b['value'])));
        $ifBelow = CLI::getOption('if-below');
        if ($ifBelow !== null && $ready >= (int) $ifBelow) {
            CLI::write("$ready boxes can cover the max bet (>= $ifBelow): nothing to do.");
            return;
        }

        $reserved = $this->openOfferBoxes();
        $split = array_values(array_filter($boxes, fn ($b) => ! isset($reserved[$b['boxId']])));
        $kept = count($boxes) - count($split); // reserved boxes that still exist
        $total = array_sum(array_map(fn ($b) => (int) $b['value'], $split));
        $count = min($maxBoxes, intdiv(max($total - House::FEE, 0), $size));
        // what is left becomes the change box: it must be 0 or a valid box
        while ($count > 0 && ($rest = $total - House::FEE - $count * $size) > 0 && $rest < House::MIN_BOX) $count--;
        if ($count < 2) {
            throw new RuntimeException(sprintf('Not enough free funds to split: %s ERG in %d boxes (%d kept for open offers), need 2 x %s ERG + fee.',
                ErgoWallet::fromNano($total), count($split), $kept, ErgoWallet::fromNano($size)));
        }

        $r = $house->send(null, null, dryRun: (bool) CLI::getOption('dry-run'),
            boxes: array_column($split, 'boxId'),               // only these boxes: open offers keep theirs
            outs: array_fill(0, $count, [$address, (string) $size]));

        CLI::write(sprintf('%s %d boxes of %s ERG from %d boxes (%s ERG); %d boxes kept for open offers.',
            CLI::getOption('dry-run') ? 'Would split into' : 'Split into', $count, ErgoWallet::fromNano($size), count($split), ErgoWallet::fromNano($total), $kept));
        CLI::write('tx: ' . $r['txId'] . (CLI::getOption('dry-run') ? ' (dry run, not sent)' : ''));
        foreach ($r['outBoxIds'] as $id) CLI::write('  box ' . $id);
    }

    /** House boxes used by offers saved in the last hour that are not settled yet: [boxId => true]. */
    private function openOfferBoxes(): array
    {
        $ids = [];
        foreach (glob(House::roundsDir() . '/*.json') ?: [] as $file) {
            $r = json_decode((string) file_get_contents($file), true);
            if (! is_array($r) || isset($r['outcome']) || strtotime($r['savedAt'] ?? '') < time() - self::KEEP_OFFERS_SECONDS) continue;
            foreach ($r['houseInputIds'] ?? [] as $id) $ids[$id] = true;
        }
        return $ids;
    }
}
