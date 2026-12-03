<?php

namespace App\Libraries;

use Ergo\Register;
use Ergo\Wallet;
use RuntimeException;

/** The house wallet and game settings from .env, shared by the game controller and the spark commands. */
final class House
{
    public const FEE = 1_100_000;
    public const MIN_BOX = 1_000_000; // smallest value a box may hold (0.001 ERG)

    public static function wallet(): Wallet
    {
        // NODE_BIN: absolute node path for cron, whose PATH may not have it (unused with the compiled ergo-wallet binary)
        // one per process: its node client keeps the connection to the node alive across calls
        static $wallet;
        return $wallet ??= new Wallet(
            env('ERGO_CLI') ?: ROOTPATH . 'vendor/dungvn3000/ergo_php/ergo-wallet.mjs',
            self::mnemonic(),
            self::network(),
            env('NODE_BIN', 'node'),
            env('ERGO_NODE_URL') ?: null,
        );
    }

    public static function mnemonic(): string
    {
        return trim((string) env('HOUSE_MNEMONIC'), " \"'") ?: throw new RuntimeException('HOUSE_MNEMONIC is not set');
    }

    /** House address (index 0), cached: deriving it spawns the CLI. */
    public static function address(): string
    {
        $key = 'ergoflip_house_' . hash('sha256', self::mnemonic() . self::network());
        return cache()->remember($key, 30 * 86400, fn () => self::wallet()->addresses()[0]['address']);
    }

    public static function network(): string
    {
        return env('ERGO_NETWORK', 'mainnet');
    }

    public static function maxBet(): int
    {
        return (int) env('GAME_MAX_BET', 1_000_000_000);
    }

    /** ['ergoTree', 'address'] of the game contract (Game::GAME_SCRIPT), compiled once per network. */
    public static function contract(): array
    {
        $script = \App\Controllers\Game::GAME_SCRIPT;
        return cache()->remember('ergoflip_contract_' . md5($script . self::network()), 30 * 86400,
            fn () => self::wallet()->compile($script));
    }

    /** On-chain value of each side: R4 of the game box is a Byte (GAME_SCRIPT); the commitment hashes it as one byte. */
    public const SIDES = ['HEAD' => 1, 'TAIL' => 0];

    /** Serialized R4 of a side ("0201" / "0200"): a Byte register. */
    public static function sideReg(string $side): string
    {
        return Register::byte(self::SIDES[$side]);
    }

    /** Side recorded in a node register (hex or {serializedValue}): 'HEAD', 'TAIL', or '' for anything else. */
    public static function side(string|array $register): string
    {
        try {
            $r = Register::decode($register);
        } catch (\InvalidArgumentException) {
            return ''; // not a Byte register at all: a box someone crafted
        }
        return $r['type'] === 'Byte' ? (string) array_search($r['value'], self::SIDES, true) : '';
    }

    /** GET on the Ergo node(s) of ERGO_NODE_URL (comma-separated = failover); null on 404. */
    public static function node(string $path): mixed
    {
        return self::wallet()->node()->get($path);
    }

    /**
     * Unspent boxes of an address as the mempool sees them, newest first, at most $limit: the address comes from an
     * unauthenticated request, so a wallet with thousands of boxes (an exchange) must not make the server load them all.
     */
    public static function recentBoxes(string $address, int $limit): array
    {
        return self::wallet()->node()->boxes($address, $limit, newestFirst: true);
    }

    /** Whether one box can pay a max bet alone with a valid change (0 or at least MIN_BOX), tokens left alone. */
    public static function coversMaxBet(array $box): bool
    {
        $v = (int) $box['value'];
        return empty($box['assets']) && ($v === self::maxBet() || $v - self::maxBet() >= self::MIN_BOX);
    }

    /**
     * True when a round can't have been played: every house box of its offer is still unspent (the game tx would spend
     * them). $unspent = boxId => true of the house's unspent boxes (mempool-aware), listed once by the caller. Lets
     * the cron and the claims list skip abandoned offers without a single node call, however many there are.
     */
    public static function notPlayed(array $round, array $unspent): bool
    {
        $ids = (array) ($round['houseInputIds'] ?? []);
        return ! isset($round['outcome']) && $ids && ! array_diff_key(array_flip($ids), $unspent);
    }

    /** boxId => true for the house's unspent boxes, as the mempool sees them. */
    public static function unspentHouseBoxes(): array
    {
        return array_fill_keys(array_column(self::wallet()->boxes(self::address()), 'boxId'), true);
    }

    /** The box if it exists and nothing spends it, not even a pending tx (confirmed, or created in the mempool). */
    public static function unspentBox(string $boxId): ?array
    {
        $box = self::node('/utxo/withPool/byId/' . $boxId);
        if ($box === null) return null; // spent in a block (or never created)
        return self::node('/transactions/unconfirmed/inputs/byBoxId/' . $boxId) === null ? $box : null;
    }

    /**
     * The unspent game box of a round, looked up by the ids its offer txs would create: the cost does not depend on
     * how many boxes sit at the (public) contract address, and a crafted box is never even read. Rounds saved before
     * gameBoxIds existed fall back to one listing of the contract address per request.
     */
    public static function gameBoxOf(array $round): ?array
    {
        if (isset($round['gameBoxIds'])) {
            foreach ((array) $round['gameBoxIds'] as $id) if ($box = self::unspentBox($id)) return $box;
            return null;
        }
        static $legacy = null;
        $legacy ??= array_column(self::wallet()->boxes(self::contract()['address']), null, 'transactionId');
        foreach ((array) ($round['txIds'] ?? []) as $txId) if (isset($legacy[$txId])) return $legacy[$txId];
        return null;
    }

    /** House takes a game box it won: reveals side + secret in OUTPUTS(0).R4/R5. Returns the tx id. */
    public static function withdraw(array $round, array $box): string
    {
        return self::wallet()->send(self::address(), (string) ($box['value'] - self::FEE), inputs: [$box['boxId']], registers: [
            'R4' => 'hex:' . self::sideReg($round['side']),
            'R5' => 'bytes:' . bin2hex($round['secret']),
        ])['txId'];
    }

    /** Where round files live: writable/rounds, or ROUNDS_DIR (tests use a temp dir, never the real games). */
    public static function roundsDir(): string
    {
        return rtrim((string) (env('ROUNDS_DIR') ?: WRITEPATH . 'rounds'), '/');
    }

    /** The saved round file of a commitment (secret included), or null. */
    public static function loadRound(string $answerHash): ?array
    {
        $file = self::roundsDir() . '/' . basename($answerHash) . '.json';
        return is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: null) : null;
    }

    /** The player's pick. Old rounds have none saved: it follows from the outcome (two sides only). */
    public static function choice(array $round): string
    {
        $won = ($round['outcome'] ?? null) === 'player';
        return $round['choice'] ?? ($won ? $round['side'] : ($round['side'] === 'HEAD' ? 'TAIL' : 'HEAD'));
    }

    /**
     * Id of the tx that spent the game box of a player win (the claim: the player's own tx, which the server never
     * sees), from the node's extra index. Null while unclaimed or not in a block yet.
     */
    public static function claimTx(array $round): ?string
    {
        foreach (array_filter([$round['gameBox'] ?? null, ...array_values((array) ($round['gameBoxIds'] ?? []))]) as $box) {
            if ($tx = self::node("/blockchain/box/byId/$box")['spentTransactionId'] ?? null) return $tx;
        }
        return null;
    }

    /** True when a withdraw failed only because another tx already spends the box (someone else withdrew first). */
    public static function alreadySpending(RuntimeException $e): bool
    {
        return $e instanceof \Ergo\WalletError && $e->reason === \Ergo\WalletError::BOX_PENDING;
    }

    /**
     * House boxes used by offers saved in the last hour that have no outcome yet: [boxId => true]. Commands that move
     * house funds (split, send) leave them alone, so a player with an open offer is not cut off.
     */
    public static function openOfferBoxIds(int $seconds = 3600): array
    {
        $ids = [];
        foreach (self::rounds() as $r) {
            if (isset($r['outcome']) || strtotime($r['savedAt'] ?? '') < time() - $seconds) continue;
            foreach ($r['houseInputIds'] ?? [] as $id) $ids[$id] = true;
        }
        return $ids;
    }

    /** All saved round files. */
    public static function rounds(): array
    {
        $read = fn (string $file) => json_decode((string) file_get_contents($file), true);
        return array_values(array_filter(array_map($read, glob(self::roundsDir() . '/*.json') ?: []), 'is_array'));
    }

    /**
     * Replaces $file with $data without ever leaving it empty or half written: every save rewrites the whole round,
     * secret included, so a full disk or a killed process mid-write must not lose it. Written to a temp file in the
     * same directory, flushed to disk, then renamed over $file (atomic on one filesystem): $file is always either the
     * old version or the new one. Owner-only (0600).
     */
    private static function writeAtomically(string $file, string $data): void
    {
        $tmp = $file . '.tmp.' . bin2hex(random_bytes(4));
        $h = fopen($tmp, 'x');
        $ok = $h !== false && chmod($tmp, 0600) && fwrite($h, $data) === strlen($data) && fflush($h) && fsync($h);
        if ($h !== false) fclose($h);
        if (! $ok || ! rename($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException('cannot save the round');
        }
    }

    /**
     * Every round, secret included, goes to writable/rounds/<commitment>.json and is never deleted: with no timeout in
     * the contract, a lost secret locks the game box for good. Merged into what is saved (callers holding the session
     * copy, without the secret, must never erase it). Owner-only file.
     */
    public static function saveRound(array $r): void
    {
        $dir = self::roundsDir();
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) throw new RuntimeException('cannot create the rounds directory');
        $file = "$dir/{$r['answerHash']}.json";
        // read-merge-write under a lock: the player's reveal and the settle cron both write round files
        $lock = fopen("$file.lock", 'c') ?: throw new RuntimeException('cannot open the round lock');
        flock($lock, LOCK_EX);
        try {
            $saved = self::loadRound($r['answerHash']) ?? [];
            // withdraw tx ids only accumulate: an empty or stale list never erases one
            if (isset($r['houseTxs'], $saved['houseTxs'])) $r['houseTxs'] = array_values(array_unique([...$saved['houseTxs'], ...$r['houseTxs']]));
            // never the full offer txs (~20 KB, the session copy carries them): settling only needs the ids. Dropping the
            // key here also slims older files the next time they are written
            $r = array_diff_key(array_merge($saved, $r), ['offers' => true]);
            // savedAt = the last write ($r + [...] would keep the first one: + never overrides an existing key)
            $json = json_encode(array_merge($r, ['savedAt' => date('c')]), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            self::writeAtomically($file, $json); // no offer goes out unless its secret is on disk
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
