<?php

namespace App\Commands;

use App\Libraries\House;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use RuntimeException;

/**
 * Settles played games nobody revealed: the browser reveals only while the player's page is open, and a player who
 * lost has no reason to come back. For every saved round whose game box (an output of one of its offer txs) is in a
 * block: house won -> the house takes the box; player won -> recorded, the box waits for the player's claim.
 * Also retries house withdraws that failed. Meant for cron, every few minutes.
 */
class Settle extends BaseCommand
{
    protected $group       = 'ErgoFlip';
    protected $name        = 'ergoflip:settle';
    protected $description = 'Take the house wins of games nobody revealed (for cron).';
    protected $usage       = 'ergoflip:settle';

    public function run(array $params)
    {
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
        // rounds still to settle: no outcome yet, or a house win whose withdraw failed
        $todo = array_filter(House::rounds(), fn ($r) => isset($r['txIds'], $r['secret'], $r['side'])
            && (! isset($r['outcome']) || ($r['outcome'] === 'house' && empty($r['houseTxs']))));
        if (! $todo) {
            CLI::write('Nothing to settle.');
            return;
        }

        $house = House::wallet();
        // unspent game boxes by the tx that created them: only an offer tx's output counts, never a crafted box
        $games = array_column($house->boxes(House::contract()['address']), null, 'transactionId');
        $settled = $waiting = 0;
        foreach ($todo as $r) {
            $box = null;
            foreach ((array) $r['txIds'] as $txId) $box ??= $games[$txId] ?? null;
            if ($box === null) continue; // not played (open or abandoned offer), or already spent
            if ($house->status($box['transactionId'])['status'] !== 'confirmed') continue; // wait for a block

            // re-read: a player's reveal may have settled it since this run started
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
                House::saveRound($base + ['outcome' => 'house', 'houseTxs' => []]); // retried on the next run
                CLI::error("{$r['answerHash']}: withdraw failed, will retry: {$e->getMessage()}");
            }
        }
        CLI::write("Settled $settled house wins, $waiting player wins waiting for their claim.");
    }
}
