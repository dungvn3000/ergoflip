<?php

namespace App\Commands;

use App\Libraries\House;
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
    protected $group       = 'ErgoFlip';
    protected $name        = 'ergoflip:settle';
    protected $description = 'Take every house win: the only place the house withdraws (for cron).';
    protected $usage       = 'ergoflip:settle';

    public function run(array $params)
    {
        // the only withdrawer: one run at a time, an overlapping run (cron firing while the last one is slow) just exits
        if (! is_dir(WRITEPATH . 'rounds')) mkdir(WRITEPATH . 'rounds', 0700, true);
        $lock = fopen(WRITEPATH . 'rounds/.settle.lock', 'c');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
            CLI::write('Another ergoflip:settle run is in progress.');
            return EXIT_SUCCESS;
        }
        try {
            $this->settle();
        } catch (RuntimeException $e) {
            CLI::error($e->getMessage());
            return EXIT_ERROR;
        }
        return EXIT_SUCCESS;
    }

    private function settle(): void
    {
        $rounds = House::rounds();
        $resent = $this->watchWithdraws($rounds);
        // rounds still to settle: no outcome yet, or a house win whose withdraw failed
        $todo = array_filter($rounds, fn ($r) => isset($r['txIds'], $r['secret'], $r['side'])
            && (! isset($r['outcome']) || ($r['outcome'] === 'house' && empty($r['houseTxs']))));
        if (! $todo) {
            CLI::write($resent ? "Re-sent $resent dropped house withdraws." : 'Nothing to settle.');
            return;
        }

        $house = House::wallet();
        $settled = $waiting = 0;
        foreach ($todo as $r) {
            $box = House::gameBoxOf($r); // by the ids its offer txs create: never a crafted box
            if ($box === null) {
                if (! isset($r['outcome'])) $this->retire($r);
                continue; // not played (open or abandoned offer), or already spent
            }
            if ($house->status($box['transactionId'])['status'] !== 'confirmed') continue; // wait for a block

            // re-read: the player's reveal may have recorded the outcome since this run started (it never withdraws)
            $now = House::loadRound($r['answerHash']);
            if (($now['outcome'] ?? null) === 'player' || ! empty($now['houseTxs'])) continue;

            $choice = House::collBytes($box['additionalRegisters']['R4'] ?? '');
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
        }
        CLI::write("Settled $settled house wins, $waiting player wins waiting for their claim" . ($resent ? ", re-sent $resent dropped withdraws." : '.'));
    }

    /**
     * A round with no outcome and no game box: once its house box was spent in a block, it is over. Spent by one of its
     * own offer txs -> played, and its box is gone without a recorded outcome: the player claimed it (through the claims
     * list) -> 'player'. Spent by anything else -> the offer can never confirm -> 'expired'. Keeps the cron's to-do list
     * from growing with every abandoned offer.
     */
    private function retire(array $r): void
    {
        $spender = House::node('/blockchain/box/byId/' . ($r['houseInputIds'][0] ?? ''))['spentTransactionId'] ?? null;
        if ($spender === null) return; // house box unspent (offer still valid) or spent only in the mempool: decide later
        House::saveRound(['answerHash' => $r['answerHash'], 'outcome' => in_array($spender, (array) $r['txIds'], true) ? 'player' : 'expired']);
    }

    /**
     * House wins whose withdraw was sent but not seen in a block yet (no settledAt): a tx can drop out of the mempool
     * (node restart, eviction) and nothing else would ever send it again, leaving the box to storage rent.
     *   last withdraw in a block, or the box spent by one of ours -> settledAt; still pending -> wait;
     *   gone, and the box unspent with no pending spender      -> withdraw again (appended to houseTxs).
     * A second withdraw can never double-pay: the box can be spent once. Returns how many were re-sent.
     */
    private function watchWithdraws(array $rounds): int
    {
        $house = House::wallet();
        $resent = 0;
        foreach ($rounds as $r) {
            if (($r['outcome'] ?? null) !== 'house' || empty($r['houseTxs']) || isset($r['settledAt']) || ! isset($r['gameBox'], $r['secret'], $r['side'])) continue;
            $last = end($r['houseTxs']);
            $status = $house->status($last)['status'];
            if ($status === 'pending') continue;
            if ($status === 'confirmed') {
                House::saveRound(['answerHash' => $r['answerHash'], 'settledAt' => date('c')]);
                continue;
            }
            // not_found: dropped. Re-send only if the box is still there and nothing is spending it
            $box = House::node('/utxo/withPool/byId/' . $r['gameBox']);
            if ($box === null) {
                $spender = House::node('/blockchain/box/byId/' . $r['gameBox'])['spentTransactionId'] ?? null;
                if ($spender !== null) {
                    House::saveRound(['answerHash' => $r['answerHash'], 'settledAt' => date('c'), 'houseTxs' => array_values(array_unique([...$r['houseTxs'], $spender]))]);
                }
                continue; // spent (recorded above) or not visible yet
            }
            if (House::node('/transactions/unconfirmed/inputs/byBoxId/' . $r['gameBox']) !== null) continue; // a pending tx spends it
            try {
                $tx = House::withdraw($r, $box);
                House::saveRound(['answerHash' => $r['answerHash'], 'houseTxs' => [...$r['houseTxs'], $tx]]);
                CLI::write("{$r['answerHash']}: withdraw {$last} dropped from the mempool, re-sent as $tx");
                $resent++;
            } catch (RuntimeException $e) {
                if (House::alreadySpending($e)) continue;
                CLI::error("{$r['answerHash']}: re-sending the dropped withdraw failed, will retry: {$e->getMessage()}");
            }
        }
        return $resent;
    }
}
