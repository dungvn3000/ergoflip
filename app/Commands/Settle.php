<?php

namespace App\Commands;

use App\Libraries\House;
use App\Libraries\Notifier;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use RuntimeException;

/**
 * The only place the house withdraws: the page's reveal records a house win but never withdraws, so two withdrawers
 * can never race on a box. For every saved round whose game box (an output of one of its offer txs) is in a block:
 * house won -> the house takes the box; player won -> recorded, the box waits for the player's claim. Also retries
 * failed withdraws and re-sends dropped ones. One run at a time. Meant for cron, every few minutes.
 */
class Settle extends BaseCommand
{
    /** Rounds that failed this run (node errors): the others still settle; the exit code tells cron something failed. */
    private int $failed = 0;

    protected $group       = 'ErgoFlip';
    protected $name        = 'ergoflip:settle';
    protected $description = 'Take every house win: the only place the house withdraws (for cron).';
    protected $usage       = 'ergoflip:settle';

    public function run(array $params)
    {
        // the only withdrawer: one run at a time, an overlapping run (cron firing while the last one is slow) just exits
        if (! is_dir(House::roundsDir())) mkdir(House::roundsDir(), 0700, true);
        $lock = fopen(House::roundsDir() . '/.settle.lock', 'c');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
            CLI::write('Another ergoflip:settle run is in progress.');
            return EXIT_SUCCESS;
        }
        try {
            $this->settle();
            if (Notifier::enabled()) foreach (Notifier::run() as $line) CLI::write($line);
        } catch (RuntimeException $e) {
            CLI::error($e->getMessage());
            return EXIT_ERROR;
        }
        return $this->failed ? EXIT_ERROR : EXIT_SUCCESS;
    }

    private function settle(): void
    {
        $rounds = House::rounds();
        $resent = $this->watchWithdraws($rounds);
        $this->recordClaims($rounds);
        // rounds still to settle: no outcome yet, or a house win whose withdraw failed
        $todo = array_filter($rounds, fn ($r) => isset($r['txIds'], $r['secret'], $r['side'])
            && (! isset($r['outcome']) || ($r['outcome'] === 'house' && empty($r['houseTxs']))));
        if (! $todo) {
            CLI::write($resent ? "Re-sent $resent dropped house withdraws." : 'Nothing to settle.');
            return;
        }

        $house = House::wallet();
        $unspent = House::unspentHouseBoxes(); // once per run: open offers are skipped without a node call
        $settled = $waiting = $open = 0;
        foreach ($todo as $r) {
            try {
                if (House::notPlayed($r, $unspent)) { $open++; continue; }
                $box = House::gameBoxOf($r); // by the ids its offer txs create: never a crafted box
                if ($box === null) {
                    if (! isset($r['outcome'])) $this->retire($r);
                    continue; // not played (open or abandoned offer), or already spent
                }
                if ($house->status($box['transactionId'])['status'] !== 'confirmed') continue; // wait for a block

                // re-read: the player's reveal may have recorded the outcome since this run started (it never withdraws)
                $now = House::loadRound($r['answerHash']);
                if (($now['outcome'] ?? null) === 'player' || ! empty($now['houseTxs'])) continue;

                $choice = House::side($box['additionalRegisters']['R4'] ?? '');
                $base = ['answerHash' => $r['answerHash'], 'choice' => $choice, 'gameTx' => $box['transactionId'], 'gameBox' => $box['boxId']];
                if ($choice === $r['side']) {
                    House::saveRound($base + ['outcome' => 'player', 'houseTxs' => []]);
                    CLI::write("{$r['answerHash']}: player won, box {$box['boxId']} waits for the claim");
                    $waiting++;
                    continue;
                }
                try {
                    $tx = House::withdraw($r, $box);
                    House::saveRound($base + ['outcome' => 'house', 'houseTxs' => [$tx], 'settledBy' => 'cron']);
                    CLI::write("{$r['answerHash']}: house won, took box {$box['boxId']} in tx $tx");
                    $settled++;
                } catch (RuntimeException $e) {
                    if (House::alreadySpending($e)) continue; // a withdraw of ours is pending already: nothing failed
                    House::saveRound($base + ['outcome' => 'house', 'houseTxs' => []]); // retried on the next run
                    CLI::error("{$r['answerHash']}: withdraw failed, will retry: {$e->getMessage()}");
                }
            } catch (\Throwable $e) {
                // one bad round (node error on one box, a damaged file) must not stop the others: logged, retried next run
                $this->failed++;
                CLI::error("{$r['answerHash']}: settle skipped this run: {$e->getMessage()}");
            }
        }
        $resentNote = $resent ? ", re-sent $resent dropped withdraws" : '';
        CLI::write("Settled $settled house wins, $waiting player wins waiting for their claim$resentNote ($open open offers skipped).");
    }

    /**
     * A round with no outcome and no unspent game box, once its house box was spent in a block:
     *   by anything else than its offer txs -> the offer can never confirm -> 'expired';
     *   by one of its offer txs -> it was played: the game box (looked up on chain, spent or not) tells who won (R4 vs
     *   side) and who spent it. House win -> 'house' with that spend as houseTxs, settledAt once it is in a block (a
     *   cron killed between its withdraw and its save ends up here); player win -> 'player' with the claim tx.
     *   A spend still only in the mempool is decided on a later run, never guessed.
     * Keeps the cron's to-do list from growing with abandoned offers.
     */
    private function retire(array $r): void
    {
        $spender = House::node('/blockchain/box/byId/' . ($r['houseInputIds'][0] ?? ''))['spentTransactionId'] ?? null;
        if ($spender === null) return; // house box unspent (offer still valid) or spent only in the mempool: decide later
        if (! in_array($spender, (array) $r['txIds'], true)) {
            House::saveRound(['answerHash' => $r['answerHash'], 'outcome' => 'expired']);
            return;
        }
        foreach ((array) ($r['gameBoxIds'] ?? []) as $id) {
            $box = House::node('/blockchain/box/byId/' . $id);
            if ($box === null) continue; // the version that was not played
            $spentBy = $box['spentTransactionId'] ?? null;
            if ($spentBy === null) return; // the game box's spend is still pending: decide on a later run
            $choice = House::side($box['additionalRegisters']['R4'] ?? ''); // the extra index API gives {serializedValue, ...}
            $base = ['answerHash' => $r['answerHash'], 'choice' => $choice, 'gameTx' => $spender, 'gameBox' => $id];
            House::saveRound($choice === $r['side']
                ? $base + ['outcome' => 'player', 'claimTx' => $spentBy]
                : $base + ['outcome' => 'house', 'houseTxs' => [$spentBy], 'settledAt' => date('c'), 'settledBy' => 'cron']);
            return;
        }
        if (! isset($r['gameBoxIds'])) House::saveRound(['answerHash' => $r['answerHash'], 'outcome' => 'player']); // legacy round: no box ids
    }

    /**
     * House wins whose withdraw was sent but not seen in a block yet (no settledAt): a tx can drop out of the mempool
     * (node restart, eviction) and nothing else would ever send it again, leaving the box to storage rent.
     * ergo_php status() with the game box as input tells:
     *   confirmed, or conflict with spentBy (the box spent in a block by one of ours) -> settledAt;
     *   pending / conflict while pending / not_found (box not visible yet)            -> wait;
     *   dropped (box unspent, nothing spending it)                                    -> withdraw again (appended to houseTxs).
     * A second withdraw can never double-pay: the box can be spent once. Returns how many were re-sent.
     */
    private function watchWithdraws(array $rounds): int
    {
        $house = House::wallet();
        $resent = 0;
        foreach ($rounds as $r) {
            try {
                $sent = ($r['outcome'] ?? null) === 'house' && ! empty($r['houseTxs']) && ! isset($r['settledAt']);
                if (! $sent || ! isset($r['gameBox'], $r['secret'], $r['side'])) continue;
                $last = end($r['houseTxs']);
                $status = $house->status($last, [$r['gameBox']]); // the game box is the withdraw's only input
                if ($status['status'] === 'confirmed') {
                    House::saveRound(['answerHash' => $r['answerHash'], 'settledAt' => date('c')]);
                    continue;
                }
                if ($status['status'] === 'conflict' && $status['spentBy'] !== null) { // spent in a block by another of ours
                    House::saveRound(['answerHash' => $r['answerHash'], 'settledAt' => date('c'), 'houseTxs' => [$status['spentBy']]]); // saveRound appends it
                    continue;
                }
                // pending, a pending spender (conflict), or the box not visible yet (not_found): wait for a later run
                if ($status['status'] !== 'dropped') continue;
                // dropped: the box is unspent and nothing is spending it, re-send
                $box = House::node('/utxo/withPool/byId/' . $r['gameBox']);
                if ($box === null) continue; // spent in between: the next run sees it
                try {
                    $tx = House::withdraw($r, $box);
                    House::saveRound(['answerHash' => $r['answerHash'], 'houseTxs' => [...$r['houseTxs'], $tx]]);
                    CLI::write("{$r['answerHash']}: withdraw {$last} dropped from the mempool, re-sent as $tx");
                    $resent++;
                } catch (RuntimeException $e) {
                    if (House::alreadySpending($e)) continue;
                    CLI::error("{$r['answerHash']}: re-sending the dropped withdraw failed, will retry: {$e->getMessage()}");
                }
            } catch (\Throwable $e) {
                // one bad round (node error on one box, a damaged file) must not stop the others: logged, retried next run
                $this->failed++;
                CLI::error("{$r['answerHash']}: withdraw check skipped this run: {$e->getMessage()}");
            }
        }
        return $resent;
    }

    /**
     * Player wins without their claim tx yet (the payout link on the stats page): looked up on the node once the player
     * has claimed, then kept in the round. An unclaimed win is asked about again each run (one node call; there are few).
     */
    private function recordClaims(array $rounds): void
    {
        foreach ($rounds as $r) {
            if (($r['outcome'] ?? null) !== 'player' || isset($r['claimTx'])) continue;
            try {
                if ($tx = House::claimTx($r)) {
                    House::saveRound(['answerHash' => $r['answerHash'], 'claimTx' => $tx]);
                    CLI::write("{$r['answerHash']}: player claimed in tx $tx");
                }
            } catch (\Throwable $e) {
                $this->failed++;
                CLI::error("{$r['answerHash']}: claim lookup skipped this run: {$e->getMessage()}");
            }
        }
    }
}
