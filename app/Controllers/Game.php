<?php

namespace App\Controllers;

use CodeIgniter\HTTP\ResponseInterface;
use ErgoWallet;
use RuntimeException;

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

    // R4 player's pick, R5 house commitment, R6 house key, R7 player key; OUTPUTS(0).R4/R5 = revealed side + secret.
    // The side must be HEAD or TAIL, so the house cannot commit to a side nobody can ever match.
    public const GAME_SCRIPT = <<<'ES'
    {
      val playerChoice = SELF.R4[Coll[Byte]].get
      val answerHash   = SELF.R5[Coll[Byte]].get
      val housePk      = SELF.R6[SigmaProp].get
      val playerPk     = SELF.R7[SigmaProp].get
      val houseChoice  = OUTPUTS(0).R4[Coll[Byte]].get
      val secret       = OUTPUTS(0).R5[Coll[Byte]].get
      val revealed = blake2b256(secret ++ houseChoice) == answerHash && (houseChoice == head || houseChoice == tail)
      sigmaProp(revealed) && (if (playerChoice == houseChoice) playerPk else housePk)
    }
    ES;

    /** Compile-time constants of GAME_SCRIPT, as UTF-8 text (compiled as Coll[Byte]). */
    public const CONSTANTS = ['head' => 'HEAD', 'tail' => 'TAIL'];

    public function index(): string
    {
        return view('game');
    }

    /** robots.txt: crawl the pages, not the JSON API; absolute sitemap URL from app.baseURL. */
    public function robots(): ResponseInterface
    {
        return $this->response->setContentType('text/plain')->setBody("User-agent: *\nDisallow: /api/\n\nSitemap: " . site_url('sitemap.xml') . "\n");
    }

    public function sitemap(): ResponseInterface
    {
        $pages = ['' => 'game', 'how-it-works' => 'how']; // path => view, lastmod = when the view last changed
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
            'constants' => self::CONSTANTS,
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
            // for players to check: recompile the script with these constants and compare with the game box's ergoTree
            'contract' => ['script' => self::GAME_SCRIPT, 'constants' => self::CONSTANTS] + $this->contract(),
        ]);
    }

    /** New offer for the player's Nautilus address. Reuses the open one if address and bet are unchanged. */
    public function start(): ResponseInterface
    {
        return $this->api(function () {
            $player = trim((string) $this->request->getJsonVar('address'));
            if (! ErgoWallet::isValidAddress($player, $this->network())) throw new \InvalidArgumentException('Invalid wallet address for ' . $this->network());
            $price = (int) ErgoWallet::toNano((string) $this->request->getJsonVar('bet'));
            if ($price < self::MIN_BET || $price > $this->maxBet()) {
                throw new \InvalidArgumentException('Bet must be between ' . ErgoWallet::fromNano(self::MIN_BET) . ' and ' . ErgoWallet::fromNano($this->maxBet()) . ' ERG');
            }

            $house = $this->house();
            if ($r = $this->round()) {
                $state = $this->roundState($r);
                if ($state === 'played') throw new RuntimeException('Your last game is on chain, waiting for the result');
                if ($state === 'unknown') throw new RuntimeException('Still checking your last offer on the node, try again in a minute');
                if ($state === 'open') {
                    if ($r['player'] === $player && $r['price'] === $price) return $this->publicRound($r);
                    // other bet: spend the house inputs back to the house so the old offer can never confirm
                    $house->send(null, null, boxes: $r['houseInputIds']);
                }
                session()->remove('round');
            }

            $side = random_int(0, 1) ? 'HEAD' : 'TAIL';
            $secret = bin2hex(random_bytes(16));
            $answerHash = ErgoWallet::blake2b256($secret . $side);
            $offer = $this->offer([
                'height'        => $this->height(),
                'network'       => $this->network(),
                'houseBoxes'    => $house->boxes($this->houseAddress()),
                'playerBoxes'   => $house->boxes($player),
                'gameAddress'   => $this->contract()['address'],
                'price'         => $price,
                'fee'           => self::FEE,
                'answerHash'    => $answerHash,
                'playerAddress' => $player,
            ]);
            $r = [
                'price'         => $price,
                'player'        => $player,
                'side'          => $side,
                'secret'        => $secret,
                'answerHash'    => $answerHash,
                'houseInputIds' => $offer['houseInputIds'],
                'txIds'         => array_map(fn ($o) => $o['txId'], $offer['offers']),
                'offers'        => $offer['offersRaw'],
            ];
            $this->saveRound($r); // before the offer leaves the server: the secret must outlive the session
            // the session never holds the secret or the side: session dumps (debug toolbar, session files) must not leak the result
            session()->set('round', array_diff_key($r, array_flip(['secret', 'side'])));
            return $this->publicRound($r);
        });
    }

    /**
     * Once the game box is in a block: house wins -> the house takes it here; player wins -> secret + box go back so
     * Nautilus signs the claim. Waiting for a block means the player can no longer swap in the other version.
     */
    public function reveal(): ResponseInterface
    {
        return $this->api(function () {
            $r = $this->round() ?? throw new RuntimeException('No open game');
            $box = $this->gameBox($r);
            if ($box === null) {
                // open, played (tx still propagating to our node) or unknown: keep waiting, never forget the secret on a guess
                if ($this->roundState($r) !== 'dead') return ['pending' => true];
                $this->saveRound($r + ['outcome' => 'expired']);
                session()->remove('round');
                throw new RuntimeException('This offer expired (the house box was used elsewhere), start a new game');
            }
            $house = $this->house();
            if ($house->status($box['transactionId'])['status'] !== 'confirmed') return ['pending' => true];

            $r += $this->loadRound($r['answerHash']); // secret + side, from the round file only
            $choice = self::collBytes($box['additionalRegisters']['R4'] ?? '');
            $won = $choice === $r['side'];
            $houseTxs = [];
            if (! $won) {
                try {
                    $houseTxs[] = $house->send($this->houseAddress(), (string) ($box['value'] - self::FEE), boxes: [$box['boxId']], regs: [
                        'R4' => 'bytes:' . bin2hex($r['side']),
                        'R5' => 'bytes:' . bin2hex($r['secret']),
                    ])['txId'];
                } catch (RuntimeException $e) {
                    log_message('error', 'ergoflip house withdraw {box}: {msg}', ['box' => $box['boxId'], 'msg' => $e->getMessage()]);
                }
            }
            $this->saveRound($r + ['outcome' => $won ? 'player' : 'house', 'gameBox' => $box['boxId'], 'houseTxs' => $houseTxs]);
            session()->remove('round');

            return [
                'coin'       => $r['side'],
                'choice'     => $choice,
                'won'        => $won,
                'bet'        => $r['price'],
                'secret'     => $r['secret'],
                'answerHash' => $r['answerHash'],
                'gameTx'     => $box['transactionId'],
                'houseTxs'   => $houseTxs,
                'claims'     => $won ? [$box] : [],
            ];
        });
    }

    private function api(callable $fn): ResponseInterface
    {
        try {
            return $this->response->setJSON($fn());
        } catch (\InvalidArgumentException $e) {
            return $this->response->setStatusCode(400)->setJSON(['error' => $e->getMessage()]);
        } catch (RuntimeException $e) {
            log_message('error', 'ergoflip: {msg}', ['msg' => $e->getMessage()]);
            return $this->response->setStatusCode(502)->setJSON(['error' => $e->getMessage()]);
        }
    }

    /**
     * The session's round. Dropped: one from the old two-box version (no txIds), and an offer stored as arrays
     * (its empty maps became [], which Nautilus rejects); neither was signed by the player, so nothing is lost.
     */
    private function round(): ?array
    {
        $r = session('round');
        if ($r && (! isset($r['txIds']) || is_array($r['offers']))) {
            log_message('warning', 'ergoflip: dropped outdated round {hash}', ['hash' => $r['answerHash'] ?? '?']);
            session()->remove('round');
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
    private function gameBox(array $r): ?array
    {
        foreach ($this->house()->boxes($this->contract()['address']) as $b) {
            if (in_array($b['transactionId'], $r['txIds'], true)) return $b;
        }
        return null;
    }

    /** played = game box exists; open = house inputs still unspent (offer can still be taken); dead = otherwise. */
    /**
     * open = house inputs unspent; played = the game tx took them (maybe still reaching our node); dead = another tx
     * took them; unknown = spent but the spender cannot be seen yet.
     * House inputs are checked BEFORE the game box: a game tx arriving between the two calls then reads as played,
     * never as dead (Nautilus submits through its own node, so ours sees the tx a moment later).
     */
    private function roundState(array $r): string
    {
        $spent = array_diff($r['houseInputIds'], array_column($this->house()->boxes($this->houseAddress()), 'boxId'));
        if (! $spent) return 'open';
        if ($this->gameBox($r) !== null) return 'played';
        foreach ($spent as $id) {
            // pending spender from the mempool, else the confirmed one from the node's index (extra index needed)
            $spender = $this->node("/transactions/unconfirmed/inputs/byBoxId/$id")['id'] ?? null;
            $spender ??= $this->node("/blockchain/box/byId/$id")['spentTransactionId'] ?? null;
            if ($spender !== null) return in_array($spender, $r['txIds'], true) ? 'played' : 'dead';
        }
        return 'unknown';
    }

    /**
     * Every round, secret included, goes to writable/rounds/<commitment>.json and is never deleted: with no timeout in
     * the contract, a lost secret locks the game box for good. Owner-only file (it holds the secret).
     */
    /** The saved round (with secret and side) of this commitment. */
    private function loadRound(string $answerHash): array
    {
        $file = WRITEPATH . 'rounds/' . basename($answerHash) . '.json';
        $r = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (! isset($r['secret'], $r['side'])) throw new RuntimeException('round file missing for ' . $answerHash);
        return ['secret' => $r['secret'], 'side' => $r['side']];
    }

    private function saveRound(array $r): void
    {
        $dir = WRITEPATH . 'rounds';
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) throw new RuntimeException('cannot create writable/rounds');
        $file = "$dir/{$r['answerHash']}.json";
        // merge into what is saved: callers holding the session copy (no secret) must never erase it
        $saved = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $r = array_merge($saved, $r);
        if (file_put_contents($file, json_encode($r + ['savedAt' => date('c')], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
            throw new RuntimeException('cannot save the round'); // no offer goes out unless its secret is on disk
        }
        chmod($file, 0600);
    }

    /** Runs bin/house-offer.mjs: game tx in both versions, house inputs signed. */
    private function offer(array $input): array
    {
        $env = getenv() + ['ERGO_PHP_DIR' => env('ERGO_PHP_DIR', ROOTPATH . '../ergo_php')];
        $env['ERGO_MNEMONIC'] = $this->houseMnemonic(); // env, not argv: argv shows in `ps`
        $proc = proc_open([env('NODE_BIN', 'node'), ROOTPATH . 'bin/house-offer.mjs'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        if (! is_resource($proc)) throw new RuntimeException('cannot start node');
        fwrite($pipes[0], json_encode($input));
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        $code = proc_close($proc);
        $data = json_decode($out, true, 512, JSON_BIGINT_AS_STRING);
        if (! is_array($data)) throw new RuntimeException("house-offer bad output (exit $code): $out $err");
        if ($code !== 0 || isset($data['error'])) throw new RuntimeException($data['error'] ?? "house-offer exit $code");
        // the txs go to Nautilus as-is: decoded as objects so empty maps (registers, extension) stay {} and not []
        $data['offersRaw'] = json_decode($out, false, 512, JSON_BIGINT_AS_STRING)->offers;
        return $data;
    }

    /** ['ergoTree', 'address'] of the game contract; compiled once (it has no per-game constants). */
    private function contract(): array
    {
        return cache()->remember('ergoflip_contract_' . md5(self::GAME_SCRIPT . $this->network()), 30 * 86400, fn () => $this->house()->compile(self::GAME_SCRIPT, array_map(fn ($v) => 'bytes:' . bin2hex($v), self::CONSTANTS)));
    }

    private function house(): ErgoWallet
    {
        return new ErgoWallet(env('ERGO_CLI') ?: throw new RuntimeException('ERGO_CLI is not set'), $this->houseMnemonic(), $this->network(), nodeUrl: env('ERGO_NODE_URL') ?: null);
    }

    private function houseMnemonic(): string
    {
        return trim((string) env('HOUSE_MNEMONIC'), " \"'") ?: throw new RuntimeException('HOUSE_MNEMONIC is not set');
    }

    private function houseAddress(): string
    {
        return cache()->remember('ergoflip_house_' . hash('sha256', $this->houseMnemonic() . $this->network()), 30 * 86400, fn () => $this->house()->addresses()[0]['address']);
    }

    /** Value of a serialized Coll[Byte] register ("0e" + length + bytes) as a string. shortcut: 1-byte length only, enough for HEAD/TAIL. */
    private static function collBytes(string $hex): string
    {
        return str_starts_with($hex, '0e') ? (string) hex2bin(substr($hex, 4)) : '';
    }

    private function network(): string
    {
        return env('ERGO_NETWORK', 'mainnet');
    }

    private function maxBet(): int
    {
        return (int) env('GAME_MAX_BET', 1_000_000_000);
    }

    private function height(): int
    {
        return $this->node('/info')['fullHeight'] ?? throw new RuntimeException('Cannot read the block height from the node');
    }

    /** GET on the Ergo node; null on 404. */
    private function node(string $path): ?array
    {
        $url = rtrim(env('ERGO_NODE_URL', 'https://sv1.erg.vn'), '/') . $path;
        $body = @file_get_contents($url, false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 15]]));
        $status = (int) (explode(' ', http_get_last_response_headers()[0] ?? '')[1] ?? 0);
        if ($status === 404) return null;
        if ($body === false || $status !== 200) throw new RuntimeException("node $status: $path");
        return json_decode($body, true, 512, JSON_BIGINT_AS_STRING) ?? throw new RuntimeException("node bad JSON: $path");
    }
}
