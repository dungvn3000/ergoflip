<?php

namespace App\Libraries;

use ErgoWallet;
use RuntimeException;

require_once rtrim(env('ERGO_PHP_DIR', ROOTPATH . '../ergo_php'), '/') . '/php/ErgoWallet.php';

/** The house wallet and game settings from .env, shared by the game controller and the spark commands. */
final class House
{
    public const FEE = 1_100_000;
    public const MIN_BOX = 1_000_000; // smallest value a box may hold (0.001 ERG)

    public static function wallet(): ErgoWallet
    {
        // NODE_BIN: absolute node path for cron, whose PATH may not have it (unused with the compiled ergo-wallet binary)
        return new ErgoWallet(env('ERGO_CLI') ?: throw new RuntimeException('ERGO_CLI is not set'), self::mnemonic(), self::network(), env('NODE_BIN', 'node'), env('ERGO_NODE_URL') ?: null);
    }

    public static function mnemonic(): string
    {
        return trim((string) env('HOUSE_MNEMONIC'), " \"'") ?: throw new RuntimeException('HOUSE_MNEMONIC is not set');
    }

    /** House address (index 0), cached: deriving it spawns the CLI. */
    public static function address(): string
    {
        return cache()->remember('ergoflip_house_' . hash('sha256', self::mnemonic() . self::network()), 30 * 86400, fn () => self::wallet()->addresses()[0]['address']);
    }

    public static function network(): string
    {
        return env('ERGO_NETWORK', 'mainnet');
    }

    public static function maxBet(): int
    {
        return (int) env('GAME_MAX_BET', 1_000_000_000);
    }
}
