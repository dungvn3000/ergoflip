<?php

namespace App\Libraries;

use ErgoWallet;

/**
 * Operator e-mails (game results, low house funds), sent by the settle cron. Recipient from .env NOTIFY_EMAIL (unset =
 * off), SMTP from CodeIgniter's email.* settings. NOTIFY_OUTBOX=<file> appends the mails to that file instead of
 * sending them (local development, tests).
 */
final class Notifier
{
    public static function enabled(): bool
    {
        return (bool) env('NOTIFY_EMAIL');
    }

    /** Sends a plain-text mail; false (logged) on failure, so the caller retries on its next run. */
    public static function send(string $subject, string $body): bool
    {
        if ($outbox = env('NOTIFY_OUTBOX')) {
            return file_put_contents($outbox, "To: " . env('NOTIFY_EMAIL') . "\nSubject: $subject\n\n$body\n---\n", FILE_APPEND | LOCK_EX) !== false;
        }
        $email = service('email');
        $email->setTo(env('NOTIFY_EMAIL'));
        $email->setSubject($subject);
        $email->setMailType('text');
        $email->setMessage($body);
        if ($email->send(false)) return true;
        log_message('error', 'ergoflip notify: mail not sent: {debug}', ['debug' => $email->printDebugger(['headers'])]);
        return false;
    }

    /**
     * One cron run of operator mails: a digest of the games settled since the last run, and a low-funds alert. State
     * (first run, last alert) lives in writable/rounds/.notify.json. Returns lines for the cron output.
     */
    public static function run(): array
    {
        $stateFile = House::roundsDir() . '/.notify.json';
        $state = is_file($stateFile) ? (json_decode((string) file_get_contents($stateFile), true) ?: []) : [];
        $out = array_filter([self::settledGames($state), self::lowFunds($state)]);
        file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT), LOCK_EX);
        return $out;
    }

    /**
     * Each round is marked notifiedAt once its mail went out, so a failed send is retried and nothing is sent twice.
     * The first run with notifications on only marks past games as notified.
     */
    private static function settledGames(array &$state): ?string
    {
        $settled = array_filter(House::rounds(), fn ($r) => in_array($r['outcome'] ?? null, ['player', 'house'], true)
            && ! isset($r['notifiedAt']));
        $markNotified = function () use ($settled) {
            foreach ($settled as $r) House::saveRound(['answerHash' => $r['answerHash'], 'notifiedAt' => date('c')]);
        };
        if (! isset($state['since'])) {
            $markNotified();
            $state['since'] = date('c');
            return 'Notifications on: ' . count($settled) . ' past games marked as already notified.';
        }
        if (! $settled) return null;

        usort($settled, fn ($a, $b) => strcmp((string) ($a['savedAt'] ?? ''), (string) ($b['savedAt'] ?? '')));
        $playerWins = count(array_filter($settled, fn ($r) => $r['outcome'] === 'player'));
        // house view: a win nets bet - withdraw fee, a loss costs the bet
        $net = array_sum(array_map(fn ($r) => $r['outcome'] === 'player' ? -(int) $r['price'] : (int) $r['price'] - House::FEE, $settled));
        $lines = array_map(fn ($r) => sprintf("%s  %s ERG  pick %s / coin %s  player %s\n    game %s",
            $r['outcome'] === 'player' ? 'PLAYER WON' : 'HOUSE WON ', ErgoWallet::fromNano((string) $r['price']),
            House::choice($r), $r['side'], $r['player'] ?? '?',
            isset($r['gameTx']) ? self::explorer('transactions', $r['gameTx']) : '-'), $settled);
        $subject = sprintf('ErgoFlip: %d game%s settled (player won %d, house won %d, house %s%s ERG)',
            count($settled), count($settled) === 1 ? '' : 's', $playerWins, count($settled) - $playerWins,
            $net >= 0 ? '+' : '-', ErgoWallet::fromNano((string) abs($net)));
        if (! self::send($subject, implode("\n\n", $lines) . "\n\nStats: " . site_url('stats'))) return null;
        $markNotified();
        return 'Mailed ' . count($settled) . ' settled games.';
    }

    /**
     * Mail when the token-free house boxes together cannot take a max bet any more (offers combine boxes when no single
     * one covers it, so only then are bets refused), at most every 6 hours while it lasts. Boxes too small for a max
     * bet alone only need a split: a line in the cron output, no mail.
     */
    private static function lowFunds(array &$state): ?string
    {
        $address = House::address();
        $boxes = House::wallet()->boxes($address);
        $total = array_sum(array_map(fn ($b) => (int) $b['value'], $boxes));
        $free = array_sum(array_map(fn ($b) => empty($b['assets']) ? (int) $b['value'] : 0, $boxes));
        $max = House::maxBet();
        if ($free === $max || $free - $max >= House::MIN_BOX) {
            unset($state['lowFundsAt']);
            return array_filter($boxes, [House::class, 'coversMaxBet']) ? null : 'No single house box covers a max bet: run php spark ergoflip:split';
        }
        if (time() - (int) ($state['lowFundsAt'] ?? 0) < 6 * 3600) return null;
        $sent = self::send('ErgoFlip: house funds low', sprintf(
            "The house cannot take a max bet of %s ERG any more.\nHouse balance: %s ERG in %d boxes.\n\nFund the house: %s\nThen split it: php spark ergoflip:split\n%s",
            ErgoWallet::fromNano((string) $max), ErgoWallet::fromNano((string) $total), count($boxes), $address, self::explorer('addresses', $address)));
        if (! $sent) return null;
        $state['lowFundsAt'] = time();
        return 'Mailed the low funds alert.';
    }

    public static function explorer(string $kind, string $id): string
    {
        return House::network() === 'testnet' ? "https://testnet.ergoplatform.com/en/$kind/$id" : "https://ergexplorer.com/$kind/$id";
    }
}
