<?php

namespace App\Controllers;

use App\Libraries\BadRequest;
use App\Libraries\House;
use App\Libraries\PublicError;
use CodeIgniter\HTTP\ResponseInterface;
use ErgoWallet;
use RuntimeException;

// ErgoWallet statics (isValidAddress, toNano) run before House is first touched, so load it here too
require_once rtrim(env('ERGO_PHP_DIR', ROOTPATH . '../ergo_php'), '/') . '/php/ErgoWallet.php';

/**
 * Coin flip vs the house, one box per game.
 * The house commits blake2b256(secret ++ side) and signs its inputs of the game tx in both versions (player picks HEAD
 * or TAIL); the player completes one with Nautilus and submits it: house and player stakes land in ONE box.
 * The winner takes it by revealing secret + side. No timeout: an unclaimed box is eventually taken by storage rent.
 */
class Game extends BaseController
{
    private const MIN_BET = 10_000_000;   // 0.01 ERG: pot minus fee must stay well above the 0.001 ERG box minimum
    private const FEE = 1_100_000;
    private const MAX_STALE = 30;
    private const MAX_WALLET_ADDRESSES = 20; // addresses of one wallet read for a bet (Nautilus' used addresses)
    private const PLAYER_BOXES = 50;      // newest boxes of the player read for a bet (the address is not authenticated)         // bet changes kept per session (each old offer stays valid until one confirms)

    // R4 player's pick (Byte: HEAD = 1, TAIL = 0), R5 house commitment, R6 house key, R7 player key; OUTPUTS(0).R4/R5 = revealed side + secret.
    // The side must be HEAD or TAIL, so the house cannot commit to a side nobody can ever match.
    public const GAME_SCRIPT = <<<'ES'
    {
      val playerChoice = SELF.R4[Byte].get
      val answerHash   = SELF.R5[Coll[Byte]].get
      val housePk      = SELF.R6[SigmaProp].get
      val playerPk     = SELF.R7[SigmaProp].get
      val houseChoice  = OUTPUTS(0).R4[Byte].get
      val secret       = OUTPUTS(0).R5[Coll[Byte]].get
      val revealed = blake2b256(secret ++ Coll(houseChoice)) == answerHash && (houseChoice == 1 || houseChoice == 0)
      sigmaProp(revealed) && (if (playerChoice == houseChoice) playerPk else housePk)
    }
    ES;

    public function index(): string
    {
        return view('game');
    }

    /** Public game stats from the saved rounds (settled games only, no secrets). Cached for a minute. */
    public function stats(): string
    {
        $stats = cache()->remember('ergoflip_stats', 60, function () {
            $rounds = array_values(array_filter(House::rounds(), fn ($r) => in_array($r['outcome'] ?? null, ['player', 'house'], true) && isset($r['side'], $r['price'])));
            usort($rounds, fn ($a, $b) => strcmp((string) ($b['savedAt'] ?? ''), (string) ($a['savedAt'] ?? '')));
            $games = [];
            foreach ($rounds as $i => $r) {
                $won = $r['outcome'] === 'player';
                // a player win is paid by the player's own claim tx, which the server never sees: it is the tx that
                // spent the game box (node extra index). Looked up for the latest games only, then kept in the round.
                if ($won && $i < 20 && ! isset($r['claimTx']) && ($r['claimTx'] = $this->claimTx($r))) {
                    House::saveRound(['answerHash' => $r['answerHash'], 'claimTx' => $r['claimTx']]);
                }
                $games[] = [
                    'at'     => $r['savedAt'] ?? null,
                    'player' => $r['player'] ?? '',
                    'bet'    => (int) $r['price'],
                    'coin'   => $r['side'],
                    // old rounds have no choice saved: it follows from the outcome (two sides only)
                    'choice' => $r['choice'] ?? ($won ? $r['side'] : ($r['side'] === 'HEAD' ? 'TAIL' : 'HEAD')),
                    'won'    => $won,
                    'gameTx' => $r['gameTx'] ?? null,
                    'payTx'  => $won ? ($r['claimTx'] ?? null) : (end($r['houseTxs']) ?: null),
                ];
            }
            $count = count($games);
            $playerWins = count(array_filter($games, fn ($g) => $g['won']));
            $daily = [];
            for ($d = 13; $d >= 0; $d--) $daily[gmdate('Y-m-d', strtotime("-$d days"))] = 0;
            foreach ($games as $g) if (isset($daily[substr((string) $g['at'], 0, 10)])) $daily[substr($g['at'], 0, 10)]++;
            return [
                'games'      => $count,
                'playerWins' => $playerWins,
                'wagered'    => array_sum(array_column($games, 'bet')),
                'players'    => count(array_unique(array_column($games, 'player'))),
                // house view: a win nets the bet minus the withdraw fee (taken from the pot), a loss costs the bet
                'houseNet'   => array_sum(array_map(fn ($g) => $g['won'] ? -$g['bet'] : $g['bet'] - self::FEE, $games)),
                'coin'       => ['HEAD' => count(array_filter($games, fn ($g) => $g['coin'] === 'HEAD')), 'TAIL' => count(array_filter($games, fn ($g) => $g['coin'] === 'TAIL'))],
                'biggestWin' => max([0, ...array_map(fn ($g) => $g['won'] ? 2 * $g['bet'] - self::FEE : 0, $games)]),
                'daily'      => $daily,
                'recent'     => array_slice($games, 0, 20),
                'updated'    => gmdate('c'),
            ];
        });
        return view('stats', ['s' => $stats, 'network' => $this->network()]);
    }

    /** Id of the tx that spent the game box of a player win (the claim), or null while unclaimed / not in a block. */
    private function claimTx(array $r): ?string
    {
        foreach (array_filter([$r['gameBox'] ?? null, ...array_values((array) ($r['gameBoxIds'] ?? []))]) as $box) {
            if ($tx = House::node("/blockchain/box/byId/$box")['spentTransactionId'] ?? null) return $tx;
        }
        return null;
    }

    /** robots.txt: crawl the pages, not the JSON API; absolute sitemap URL from app.baseURL. */
    public function robots(): ResponseInterface
    {
        return $this->response->setContentType('text/plain')->setBody("User-agent: *\nDisallow: /api/\n\nSitemap: " . site_url('sitemap.xml') . "\n");
    }

    public function sitemap(): ResponseInterface
    {
        $pages = ['' => 'game', 'how-it-works' => 'how', 'stats' => 'stats']; // path => view, lastmod = when the view last changed
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($pages as $path => $view) {
            $xml .= '  <url><loc>' . esc(site_url($path)) . '</loc><lastmod>' . date('Y-m-d', filemtime(APPPATH . "Views/$view.php")) . "</lastmod></url>\n";
        }
        return $this->response->setContentType('application/xml')->setBody($xml . "</urlset>\n");
    }

    public function how(): string
    {
        return view('how', [
            'script'    => self::GAME_SCRIPT,
            'contract'  => $this->contract(),
            'network'   => $this->network(),
            'minBet'    => ErgoWallet::fromNano(self::MIN_BET),
            'maxBet'    => ErgoWallet::fromNano($this->maxBet()),
            'fee'       => ErgoWallet::fromNano(self::FEE),
        ]);
    }

    public function state(): ResponseInterface
    {
        return $this->api(fn () => [
            'network' => $this->network(),
            'round'   => ($r = $this->round()) ? $this->publicRound($r) : null,
            'minBet'  => self::MIN_BET,
            'maxBet'  => $this->maxBet(),
            // for players to check: recompile the script and compare with the game box's ergoTree
            'contract' => ['script' => self::GAME_SCRIPT] + $this->contract(),
        ]);
    }

    /** New offer for the player's Nautilus address. Reuses the open one if address and bet are unchanged. */
    public function start(): ResponseInterface
    {
        return $this->api(function () {
            // untrusted JSON: anything but a string (an array, a number...) is rejected before any cast
            $player = $this->request->getJsonVar('address');
            $bet = $this->request->getJsonVar('bet');
            if (! $this->isPlayerAddress($player = is_string($player) ? trim($player) : $player)) throw new BadRequest('Invalid wallet address for ' . $this->network());
            // the wallet's other addresses (Nautilus spreads ERG over many): the bet may be paid from any of them.
            // Unauthenticated like the main one: listing someone else's address only yields an offer you cannot sign
            $wallet = $this->request->getJsonVar('addresses') ?? [];
            if (! is_array($wallet) || count($wallet) > self::MAX_WALLET_ADDRESSES) throw new BadRequest('Invalid wallet addresses');
            foreach ($wallet as $a) if (! $this->isPlayerAddress($a)) throw new BadRequest('Invalid wallet address for ' . $this->network());
            $wallet = array_values(array_unique([$player, ...$wallet]));
            if (! is_string($bet)) throw new BadRequest('Invalid bet');
            try {
                $price = (int) ErgoWallet::toNano($bet);
            } catch (\InvalidArgumentException) {
                throw new BadRequest('Invalid bet'); // not a number, or more than 9 decimals
            }
            if ($price < self::MIN_BET || $price > $this->maxBet()) {
                throw new BadRequest('Bet must be between ' . ErgoWallet::fromNano(self::MIN_BET) . ' and ' . ErgoWallet::fromNano($this->maxBet()) . ' ERG');
            }

            $house = $this->house();
            $reuse = null;
            if ($r = $this->round()) {
                $state = $this->roundState($this->slot());
                if ($state === 'played') throw new PublicError('Your last game is on chain, waiting for the result');
                if ($state === 'unknown') throw new PublicError('Still checking your last offer on the node, try again in a minute');
                if ($state === 'open') {
                    if ($r['player'] === $player && $r['price'] === $price) return $this->publicRound($r);
                    // Other bet: no cancel transaction (it would cost the house a fee per call, an easy drain). The new
                    // offer spends the same house boxes, so at most one offer of this session can ever confirm; the old
                    // ones stay known (stale) so whichever the player submits is revealed and settled.
                    $stale = session('stale') ?? [];
                    if (count($stale) >= self::MAX_STALE) throw new PublicError('Too many bet changes: play your current offer or wait for it to expire');
                    $stale[] = array_intersect_key($r, array_flip(['answerHash', 'txIds', 'gameBoxIds', 'houseInputIds', 'price', 'player']));
                    session()->set('stale', $stale);
                    $reuse = $r['houseInputIds'];
                } else {
                    $this->clearSlot(); // dead: its house boxes went elsewhere, none of its offers can confirm
                }
            }

            $side = random_int(0, 1) ? 'HEAD' : 'TAIL';
            $secret = bin2hex(random_bytes(16));
            $answerHash = ErgoWallet::blake2b256($secret . chr(House::SIDES[$side]));
            $playerBoxes = [];
            $truncated = false; // one address had more boxes than we read: its older ones were not considered
            try {
                $offer = $this->offer([
                    'height'        => $this->height(),
                    'network'       => $this->network(),
                    'houseBoxes'    => $house->boxes($this->houseAddress()),
                    'playerBoxes'   => $playerBoxes = array_merge(...array_map(function ($a) use (&$truncated) {
                        $boxes = House::recentBoxes($a, self::PLAYER_BOXES);
                        $truncated = $truncated || count($boxes) >= self::PLAYER_BOXES;
                        return $boxes;
                    }, $wallet)),
                    'gameAddress'   => $this->contract()['address'],
                    'price'         => $price,
                    'fee'           => self::FEE,
                    'answerHash'    => $answerHash,
                    'playerAddress' => $player,
                    'reuseHouseBoxIds' => $reuse,
                ]);
            } catch (RuntimeException $e) {
                // only the newest boxes are read: many small ones may not add up; one box sent to yourself fixes it
                if (str_contains($e->getMessage(), 'not enough ERG') && $truncated) {
                    throw new PublicError('Your wallet has too many small boxes for this bet: send your whole balance to yourself in Nautilus (one box), then try again');
                }
                throw $e;
            }
            $r = [
                'price'         => $price,
                'player'        => $player,
                'side'          => $side,
                'secret'        => $secret,
                'answerHash'    => $answerHash,
                'houseInputIds' => $offer['houseInputIds'],
                'txIds'         => array_map(fn ($o) => $o['txId'], $offer['offers']),
                'gameBoxIds'    => array_map(fn ($o) => $o['gameBoxId'], $offer['offers']),
                'offers'        => $offer['offersRaw'],
            ];
            // before the offer leaves the server: the secret must outlive the session. The full offer txs stay out of
            // the file (~20 KB -> ~1 KB): only the session/page need them; settling uses the ids below
            $this->saveRound($r);
            // the session never holds the secret or the side: session dumps (debug toolbar, session files) must not leak the result
            session()->set('round', array_diff_key($r, array_flip(['secret', 'side'])));
            return $this->publicRound($r);
        });
    }

    /**
     * Result of a game once its game box is in a block: house wins -> recorded, `php spark ergoflip:settle` takes the
     * box; player wins -> secret + box go back so Nautilus signs the claim. Waiting for a block means the player can no longer swap in the other
     * version. With {answerHash} it works without the session (expired session, lost response, another device):
     * revealing then is harmless, since only the player's key (R7) can spend a box the player won.
     */
    /**
     * The player walks away from an open offer: the session forgets it, so the next NEW GAME starts a fresh one. No
     * cancel transaction (a fee per call would drain the house): the old offer stays valid until a later game spends
     * its house box, and its round file lets the cron settle it if it is ever played.
     */
    public function cancel(): ResponseInterface
    {
        return $this->api(function () {
            if ($slot = $this->slot()) {
                $state = $this->roundState($slot);
                if ($state === 'played') throw new PublicError('Your game is already on chain, waiting for the result');
                if ($state === 'unknown') throw new PublicError('Still checking your offer on the node, try again in a minute');
                $this->clearSlot();
            }
            return ['round' => null];
        });
    }

    public function reveal(): ResponseInterface
    {
        return $this->api(function () {
            $hash = $this->request->getJsonVar('answerHash');
            if ($hash !== null) {
                if (! is_string($hash) || ! preg_match('/^[0-9a-f]{64}$/', $hash)) throw new BadRequest('Invalid game id');
                $saved = House::loadRound($hash) ?? throw new BadRequest('Unknown game');
                $slot = [array_diff_key($saved, array_flip(['secret', 'side']))]; // the secret is loaded only once the box is confirmed
            } else {
                $slot = $this->slot() ?: throw new PublicError('No open game');
            }
            // settled by `php spark ergoflip:settle` while the player was away: the house already took the box
            foreach ($slot as $r) {
                if ($done = $this->houseSettled($r['answerHash'])) {
                    $this->forgetInSession($r['answerHash']);
                    return $this->result($done, false, []);
                }
            }
            [$r, $box] = $this->gameBox($slot) ?? [null, null]; // whichever of the offers the player submitted
            if ($box === null) {
                foreach ($slot as $x) {
                    // a player win already claimed: its box is gone, the result stays
                    $done = House::loadRound($x['answerHash']);
                    if (($done['outcome'] ?? null) === 'player') {
                        $this->forgetInSession($x['answerHash']);
                        return $this->result($done, true, []) + ['claimed' => true];
                    }
                }
                // open, played (tx still propagating to our node) or unknown: keep waiting, never forget the secret on a guess
                $state = $this->roundState($slot);
                if ($state === 'open') return ['pending' => true, 'open' => true]; // not submitted (yet)
                if ($state !== 'dead') return ['pending' => true];
                foreach ($slot as $x) $this->saveRound($x + ['outcome' => 'expired']);
                $this->forgetInSession(end($slot)['answerHash']);
                throw new PublicError('This offer expired (the house box was used elsewhere), start a new game');
            }
            $house = $this->house();
            if ($house->status($box['transactionId'])['status'] !== 'confirmed') return ['pending' => true];

            $r += $this->loadRound($r['answerHash']); // secret + side, from the round file only
            $choice = House::side($box['additionalRegisters']['R4'] ?? '');
            $won = $choice === $r['side'];
            // a house win is only recorded here: the settle cron is the one place that withdraws (no two withdrawers)
            $r += ['choice' => $choice, 'gameTx' => $box['transactionId'], 'gameBox' => $box['boxId'], 'houseTxs' => []];
            $this->saveRound($r + ['outcome' => $won ? 'player' : 'house']);
            $r['houseTxs'] = House::loadRound($r['answerHash'])['houseTxs'] ?? []; // the cron's withdraw, if it already ran
            $this->forgetInSession($r['answerHash']); // the other offers of the session spent the same house boxes: dead now
            return $this->result($r, $won, $won ? [$box] : []);
        });
    }

    /**
     * A plausible player (P2PK) address for this network. Length first: base58 decoding is quadratic, so a 50 KB
     * "address" would hold a PHP worker for tens of seconds; P2PK addresses are 51 characters.
     */
    private function isPlayerAddress(mixed $address): bool
    {
        // P2PK only: the game box pays a win to the player's key (R7), and Nautilus addresses are P2PK
        return is_string($address) && strlen($address) <= 64 && ErgoWallet::publicKey($address, $this->network()) !== null;
    }

    /**
     * Unclaimed wins of an address: every saved round of that player whose game box is in a block, unspent, and won
     * by the player, with its secret. Lets the player claim from any device, whatever happened to the session or
     * the browser storage. Safe to reveal: only the player's key (R7) can spend those boxes.
     */
    public function claims(): ResponseInterface
    {
        return $this->api(function () {
            $address = $this->request->getGet('address');
            if (! $this->isPlayerAddress($address)) throw new BadRequest('Invalid wallet address for ' . $this->network());
            $mine = array_filter(House::rounds(), fn ($r) => ($r['player'] ?? null) === $address
                && isset($r['txIds'], $r['secret'], $r['side']) && in_array($r['outcome'] ?? 'player', ['player'], true));
            if (! $mine) return ['claims' => []];

            $unspent = null; // listed once, only if some round has no outcome yet
            $claims = [];
            foreach ($mine as $r) {
                if (! isset($r['outcome']) && House::notPlayed($r, $unspent ??= House::unspentHouseBoxes())) continue;
                $box = House::gameBoxOf($r);
                // in a block FIRST, for every box, won or lost: comparing R4 with the side before that (and doing more
                // work only for wins) let a player time this endpoint to learn the result while the game tx was still
                // in the mempool, and try to replace a losing one
                if ($box === null || House::node('/blockchain/transaction/byId/' . $box['transactionId']) === null) continue;
                if (House::side($box['additionalRegisters']['R4'] ?? '') !== $r['side']) continue;
                $claims[] = $this->result($r + ['choice' => $r['side'], 'gameTx' => $box['transactionId']], true, [$box]);
            }
            return ['claims' => $claims];
        });
    }

    /** The saved round if the house already withdrew its win (by reveal or by the settle cron), else null. */
    private function houseSettled(string $answerHash): ?array
    {
        $saved = House::loadRound($answerHash);
        return ($saved['outcome'] ?? null) === 'house' && ! empty($saved['houseTxs']) ? $saved : null;
    }

    /** Reveal response: the round with its secret, side and payout txs. */
    private function result(array $r, bool $won, array $claims): array
    {
        return [
            'coin'       => $r['side'],
            'choice'     => $r['choice'] ?? null, // older or retired rounds may lack it: never a 500
            'won'        => $won,
            'bet'        => $r['price'],
            'secret'     => $r['secret'],
            'answerHash' => $r['answerHash'],
            'gameTx'     => $r['gameTx'] ?? null,
            'houseTxs'   => $r['houseTxs'] ?? [],
            'claims'     => $claims,
        ];
    }

    private function api(callable $fn): ResponseInterface
    {
        try {
            return $this->response->setJSON($fn());
        } catch (BadRequest $e) {
            return $this->response->setStatusCode(400)->setJSON(['error' => $e->getMessage()]);
        } catch (PublicError $e) {
            // not 502/504: Cloudflare replaces those bodies with its own error page, and the player would lose the message
            return $this->response->setStatusCode(409)->setJSON(['error' => $e->getMessage()]);
        } catch (RuntimeException|\InvalidArgumentException $e) {
            // may carry node output, server paths or config details (a library's InvalidArgumentException is not the
            // player's fault: e.g. no ERGO_NODE_URL): logged in full, never shown
            log_message('error', 'ergoflip: {msg}', ['msg' => $e->getMessage()]);
            return $this->response->setStatusCode(503)->setJSON(['error' => 'Service temporarily unavailable, please try again']);
        } catch (\Throwable $e) {
            // anything else (warnings turned into ErrorException, type errors...) must never reach CodeIgniter's error
            // page: in development it dumps $_SERVER, which holds HOUSE_MNEMONIC from .env
            log_message('critical', 'ergoflip {class}: {msg} at {file}:{line}', ['class' => $e::class, 'msg' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()]);
            return $this->response->setStatusCode(500)->setJSON(['error' => 'Internal error, please try again']);
        }
    }

    /**
     * The session's round. Dropped: one from the old two-box version (no txIds), and an offer stored as arrays
     * (its empty maps became [], which Nautilus rejects); neither was signed by the player, so nothing is lost.
     * Also dropped: a round whose file is gone (deleted or lost): without its secret it can never be revealed, and
     * keeping it would block new games ("waiting for the result") until the session expires.
     */
    private function round(): ?array
    {
        $r = session('round');
        if ($r && (! isset($r['txIds']) || is_array($r['offers']))) {
            log_message('warning', 'ergoflip: dropped outdated round {hash}', ['hash' => $r['answerHash'] ?? '?']);
            session()->remove(['round', 'stale']);
            return null;
        }
        if ($r && House::loadRound((string) $r['answerHash']) === null) {
            log_message('error', 'ergoflip: round file missing for {hash}, dropped from the session', ['hash' => $r['answerHash']]);
            session()->remove(['round', 'stale']);
            return null;
        }
        return $r;
    }

    /** What the browser may see: never the secret or the side before reveal. */
    private function publicRound(array $r): array
    {
        return array_intersect_key($r, array_flip(['price', 'player', 'answerHash', 'offers']));
    }

    /** The game box of this round: only an output of one of the two offer txs counts, never a box someone crafted. */
    /** All offers of this session that may still confirm: the stale ones, then the current one. They share house boxes. */
    private function slot(): array
    {
        $r = $this->round();
        return $r ? [...(session('stale') ?? []), $r] : [];
    }

    private function clearSlot(): void
    {
        session()->remove(['round', 'stale']);
    }

    /** Clears the session's offers if this game is one of them (they share house boxes: settled or dead together). */
    private function forgetInSession(string $answerHash): void
    {
        if (in_array($answerHash, array_column($this->slot(), 'answerHash'), true)) $this->clearSlot();
    }

    /**
     * [round, game box] for the offer of $slot the player submitted: only an output of one of its offer txs counts,
     * never a box someone crafted. Null if none is on our node yet.
     */
    private function gameBox(array $slot): ?array
    {
        foreach ($slot as $r) if ($box = House::gameBoxOf($r)) return [$r, $box];
        return null;
    }

    /** played = game box exists; open = house inputs still unspent (offer can still be taken); dead = otherwise. */
    /**
     * open = house inputs unspent; played = the game tx took them (maybe still reaching our node); dead = another tx
     * took them (seen once it is in a block); unknown = spent, spender not in a block yet.
     * House inputs are checked BEFORE the game box: a game tx arriving between the two calls then reads as played,
     * never as dead (Nautilus submits through its own node, so ours sees the tx a moment later).
     */
    private function roundState(array $slot): string
    {
        $current = end($slot); // every offer of the slot spends these same house boxes
        $spent = array_diff($current['houseInputIds'], array_column($this->house()->boxes($this->houseAddress()), 'boxId'));
        if (! $spent) return 'open';
        if ($this->gameBox($slot) !== null) return 'played';
        $ours = array_merge(...array_map(fn ($r) => array_values((array) $r['txIds']), $slot));
        foreach ($spent as $id) {
            // who spent it, from the node's extra index: known once that tx is in a block. A spend still in the mempool
            // cannot be attributed (the node's mempool input endpoint gives the input, not the spending tx id), so it
            // stays unknown: callers keep waiting rather than guess
            $spender = $this->node("/blockchain/box/byId/$id")['spentTransactionId'] ?? null;
            if ($spender !== null) return in_array($spender, $ours, true) ? 'played' : 'dead';
        }
        return 'unknown';
    }

    /** Secret + side of a round, from its file only (never from the session). */
    private function loadRound(string $answerHash): array
    {
        $r = House::loadRound($answerHash);
        if (! isset($r['secret'], $r['side'])) throw new RuntimeException('round file missing for ' . $answerHash);
        return ['secret' => $r['secret'], 'side' => $r['side']];
    }

    private function saveRound(array $r): void
    {
        House::saveRound($r);
    }

    /**
     * House side of a one-box coin flip: the game tx in both versions (player picks HEAD or TAIL), with ONLY the house
     * inputs signed (ergo_php `build --sign`). Both versions spend the same boxes, so at most one can ever confirm. The
     * player completes one with Nautilus' sign_tx_inputs: the house signed before knowing the pick, so it cannot back out.
     */
    private function offer(array $p): array
    {
        $houseIn = $this->pickHouseBoxes($p['houseBoxes'], $p['price'], $p['reuseHouseBoxIds']);
        $playerIn = $this->pickPlayerBoxes($p['playerBoxes'], $p['price'] + $p['fee']);
        $change = self::total($houseIn) - $p['price'];
        $spec = fn (string $side) => [
            'height'        => $p['height'],
            'inputs'        => [...$houseIn, ...$playerIn],
            'outputs'       => [
                ['address' => $p['gameAddress'], 'value' => 2 * $p['price'], 'registers' => [ // OUTPUTS(0) = the one game box
                    'R4' => 'hex:' . House::sideReg($side),   // player's pick
                    'R5' => 'bytes:' . $p['answerHash'],      // house commitment blake2b256(secret ++ side)
                    'R6' => 'pk:' . $this->houseAddress(),
                    'R7' => 'pk:' . $p['playerAddress'],
                ]],
                ...($change > 0 ? [['address' => $this->houseAddress(), 'value' => $change]] : []), // house change, exact
            ],
            'fee'           => $p['fee'],
            'changeAddress' => $p['playerAddress'], // player pays the fee; the rest of the player's inputs come back to them
        ];
        try {
            // decoded as objects: the txs go to Nautilus as-is, empty maps (registers, extension) must stay {} and not []
            $built = $this->house()->build([$spec('HEAD'), $spec('TAIL')], sign: true, objects: true);
        } catch (RuntimeException $e) {
            // the house stake is checked above, so Fleet's InsufficientInputs means the player's boxes miss bet + fee
            if (str_starts_with($e->getMessage(), 'Insufficient inputs')) throw new PublicError('not enough ERG in your wallet for this bet + fee');
            throw $e;
        }
        $offers = new \stdClass();
        foreach (['HEAD', 'TAIL'] as $n => $side) {
            $tx = $built->txs[$n];
            if (! $tx->otherInputs) throw new PublicError('not enough ERG in your wallet for this bet + fee');
            // gameBoxId: the game box this version would create (box ids derive from tx id + index): looked up directly later
            $offers->$side = (object) ['txId' => $tx->txId, 'gameBoxId' => $tx->outputBoxIds[0], 'unsigned' => $tx->unsigned, 'signed' => $tx->signed, 'playerIndexes' => $tx->otherInputs];
        }
        return [
            'houseInputIds' => array_column($houseIn, 'boxId'),
            'offers'        => array_map(fn ($o) => ['txId' => $o->txId, 'gameBoxId' => $o->gameBoxId], (array) $offers),
            'offersRaw'     => $offers,
        ];
    }

    /**
     * House stake, token-free (no house token may end up in the player's change); change zero or a valid box. One box at
     * random among those that cover the bet alone: concurrent players then rarely pick the same box (offers sharing a box
     * are exclusive: the first one submitted wins). $reuse (bet change): exactly the open offer's house boxes, so the old
     * and new offers exclude each other on chain.
     */
    private function pickHouseBoxes(array $boxes, int $price, ?array $reuse): array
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
    private function pickPlayerBoxes(array $boxes, int $need): array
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
        throw new PublicError('not enough ERG in your wallet for this bet + fee');
    }

    private static function total(array $boxes): int
    {
        return array_sum(array_map(fn ($b) => (int) $b['value'], $boxes));
    }

    private function contract(): array
    {
        return House::contract();
    }

    private function house(): ErgoWallet
    {
        return House::wallet();
    }

    private function houseAddress(): string
    {
        return House::address();
    }

    private function network(): string
    {
        return House::network();
    }

    private function maxBet(): int
    {
        return House::maxBet();
    }

    private function height(): int
    {
        return $this->node('/info')['fullHeight'] ?? throw new RuntimeException('Cannot read the block height from the node');
    }

    /** GET on the Ergo node; null on 404. */
    private function node(string $path): ?array
    {
        return House::node($path);
    }
}
