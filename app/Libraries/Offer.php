<?php

namespace App\Libraries;

use Ergo\WalletError;

/**
 * The house's offer for one game: picks the house and player boxes, then builds and half-signs the game tx in both
 * versions. Box picking is pure (testable without a node); build() calls the CLI.
 */
final class Offer
{
    /**
     * House side of a one-box coin flip: the game tx in both versions (player picks HEAD or TAIL), with ONLY the house
     * inputs signed (ergo_php `build --sign`). Both versions spend the same boxes, so at most one can ever confirm. The
     * player completes one with Nautilus' sign_tx_inputs: the house signed before knowing the pick, so it cannot back out.
     */
    public static function build(array $p): array
    {
        $houseIn = self::pickHouseBoxes($p['houseBoxes'], $p['price'], $p['reuseHouseBoxIds']);
        $playerIn = self::pickPlayerBoxes($p['playerBoxes'], $p['price'] + $p['fee']);
        $change = self::total($houseIn) - $p['price'];
        $spec = fn (string $side) => [
            'height'        => $p['height'],
            'inputs'        => [...$houseIn, ...$playerIn],
            'outputs'       => [
                ['address' => $p['gameAddress'], 'value' => 2 * $p['price'], 'registers' => [ // OUTPUTS(0) = the one game box
                    'R4' => 'hex:' . House::sideReg($side),   // player's pick
                    'R5' => 'bytes:' . $p['answerHash'],      // house commitment blake2b256(secret ++ side)
                    'R6' => 'pk:' . House::address(),
                    'R7' => 'pk:' . $p['playerAddress'],
                ]],
                ...($change > 0 ? [['address' => House::address(), 'value' => $change]] : []), // house change, exact
            ],
            'fee'           => $p['fee'],
            'changeAddress' => $p['playerAddress'], // player pays the fee; the rest of the player's inputs come back to them
        ];
        try {
            // decoded as objects: the txs go to Nautilus as-is, empty maps (registers, extension) must stay {} and not []
            $built = House::wallet()->build([$spec('HEAD'), $spec('TAIL')], sign: true, objects: true);
        } catch (WalletError $e) {
            // the house stake is checked above, so Fleet's InsufficientInputs means the player's boxes miss bet + fee
            if ($e->reason === WalletError::INSUFFICIENT_INPUTS) throw new NotEnoughErg();
            throw $e;
        }
        $offers = new \stdClass();
        foreach (['HEAD', 'TAIL'] as $n => $side) {
            $tx = $built->txs[$n];
            if (! $tx->otherInputs) throw new NotEnoughErg();
            // gameBoxId: the game box this version would create (box ids derive from tx id + index): looked up directly later
            $offers->$side = (object) [
                'txId'          => $tx->txId,
                'gameBoxId'     => $tx->outputBoxIds[0],
                'unsigned'      => $tx->unsigned,
                'signed'        => $tx->signed,
                'playerIndexes' => $tx->otherInputs,
            ];
        }
        return [
            'houseInputIds' => array_column($houseIn, 'boxId'),
            'offers'        => array_map(fn ($o) => ['txId' => $o->txId, 'gameBoxId' => $o->gameBoxId], (array) $offers),
            'offersRaw'     => $offers,
        ];
    }

    /**
     * House stake, token-free (no house token may end up in the player's change); change zero or a valid box. One box at
     * random among those that cover the bet alone, the biggest (the reserve) only when no other one does: concurrent
     * players then rarely pick the same box (offers sharing a box are exclusive: the first one submitted wins). $reuse (bet change): exactly the open offer's house boxes, so the old
     * and new offers exclude each other on chain.
     */
    public static function pickHouseBoxes(array $boxes, int $price, ?array $reuse): array
    {
        $fits = fn (int $v) => $v === $price || $v - $price >= House::MIN_BOX;
        $free = array_values(array_filter($boxes, fn ($b) => empty($b['assets'])));
        if ($reuse) {
            $byId = array_column($free, null, 'boxId');
            $picked = array_map(fn ($id) => $byId[$id] ?? throw new PublicError("your open offer's house box is gone, start a new game"), $reuse);
            if (! $fits(self::total($picked))) throw new PublicError("your open offer's house box cannot cover this bet: play it or wait for it to expire");
            return $picked;
        }
        $single = array_values(array_filter($free, fn ($b) => $fits((int) $b['value'])));
        // the biggest box is the reserve (ergoflip:split leaves the rest of the wallet in it): while other boxes fit, it
        // stays out, so a pending game never locks most of the house funds
        if (count($single) > 1) {
            usort($single, fn ($a, $b) => (int) $a['value'] <=> (int) $b['value']);
            array_pop($single);
        }
        if ($single) return [$single[random_int(0, count($single) - 1)]];
        usort($free, fn ($a, $b) => (int) $b['value'] <=> (int) $a['value']); // no single box is enough: biggest first
        $picked = [];
        foreach ($free as $b) {
            if ($fits(self::total($picked))) break;
            $picked[] = $b;
        }
        if (! $fits(self::total($picked))) throw new PublicError('the house cannot cover this bet right now');
        return $picked;
    }

    /**
     * Player stake + fee: only the boxes needed, so a game tx neither drags the wallet's big box or tokens along (shown
     * on the explorer, and locked while pending). Smallest token-free box that covers it alone; else token-free boxes,
     * biggest first; tokens only when nothing else covers it (they then come back in the change). Change must be zero or
     * a valid box, and a valid box whenever tokens ride along.
     */
    public static function pickPlayerBoxes(array $boxes, int $need): array
    {
        $ok = fn (int $sum, bool $tokens) => $sum >= $need && ((! $tokens && $sum === $need) || $sum - $need >= House::MIN_BOX);
        $plain = array_values(array_filter($boxes, fn ($b) => empty($b['assets'])));
        $single = array_values(array_filter($plain, fn ($b) => $ok((int) $b['value'], false)));
        usort($single, fn ($a, $b) => (int) $a['value'] <=> (int) $b['value']);
        if ($single) return [$single[0]];
        foreach ([$plain, $boxes] as $pool) {
            usort($pool, fn ($a, $b) => (int) $b['value'] <=> (int) $a['value']);
            [$out, $sum, $tokens] = [[], 0, false];
            foreach ($pool as $b) {
                $out[] = $b;
                $sum += (int) $b['value'];
                $tokens = $tokens || ! empty($b['assets']);
                if ($ok($sum, $tokens)) return $out;
            }
        }
        throw new NotEnoughErg();
    }

    private static function total(array $boxes): int
    {
        return array_sum(array_map(fn ($b) => (int) $b['value'], $boxes));
    }
}
