# ErgoFlip

A provably fair coin flip against the house on the [Ergo](https://ergoplatform.org) blockchain.
Players bet ERG from their [Nautilus](https://github.com/nautls/nautilus-wallet) wallet; the server never holds their funds.

![ErgoFlip](public/img/og-banner.jpg)

> **A demo of ErgoScript, not a casino.** ErgoFlip shows how a two-party game can be built on eUTXO, so the contract is
> kept as simple as possible: one box, a few lines anyone can read. That is why one known gap is deliberately not
> fixed: [front-running](#front-running-a-lesson-in-mev) while the game tx waits in the mempool. Closing it would make
> the contract much bigger (a second commitment, a reveal step and a timeout branch). **Only play with small amounts.**

## How it works

1. **New game**: the house picks a random side and a 128-bit secret, and shows only the commitment
   `blake2b256(secret ++ side)`. It builds the game transaction twice (one per possible pick) and **signs its own stake
   in both** before the player chooses.
2. **Pick**: the player picks HEAD or TAIL; Nautilus signs only the player's inputs of that version (`sign_tx_inputs`)
   and submits it. One transaction puts both stakes in **one game box**: `2 × bet`, R4 = pick, R5 = commitment,
   R6 = house key, R7 = player key.
3. **Reveal**: once the game box is in a block, the house reveals. House wins: the server takes the box. Player wins:
   the secret goes to the browser and the player presses **CLAIM PRIZE**.

Why neither side can cheat:

- The house cannot change its side: the contract only opens the box when secret + side match R5, and the side must be HEAD or TAIL.
- The house cannot skip games it would lose **once the game tx is in a block**: it signed both versions before the pick.
  While the tx waits in the mempool there is a gap, see [Front-running](#front-running-a-lesson-in-mev).
- The player cannot see the side early (only the hash) nor switch pick (both versions spend the same boxes; the house reveals only after a block).
- Nobody can change the stakes: every signature covers the whole transaction.
- The browser checks that both offers lock the bets in the published contract before signing.

The contract has **no timeout**: an unclaimed box eventually goes to Ergo's storage rent. See the in-app
**How it works** page (`/how-it-works`) for the full contract and rules.

### Game contract

```scala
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
```

R4 is a `Byte`: HEAD = 1, TAIL = 0. The commitment is `blake2b256(secret ++ side byte)`. No compile-time constants. Source of truth: `Game::GAME_SCRIPT` in `app/Controllers/Game.php`.

## Ergo (eUTXO) vs Ethereum (accounts)

How the contract model changes a game like this one. Security has two layers, the contract and the network, and
each chain wins one of them.

**Contract level: eUTXO is safer by design.**

| Risk | Ethereum (accounts) | Ergo (eUTXO) |
|---|---|---|
| Reentrancy (The DAO and many hacks since) | Contracts call each other mid-execution, so a callee can re-enter before state is updated | Not possible: a script only answers "may this box be spent?", and a box is spent exactly once |
| Unlimited token approvals | `approve()` leaves a standing allowance; a hacked contract drains wallets | Tokens sit in the owner's boxes; spending them needs the owner's signature on that exact tx |
| Knowing the outcome | Known only when the tx executes; state can change after signing; a failed tx still costs gas | Known in advance: inputs and outputs are fixed when signed, so the tx is valid as shown or rejected at no cost |
| Front-running / MEV | Others insert txs before or around yours to change your result | Nobody can change what your tx does, but whoever owns one of its inputs can still void it with a conflicting tx (see [Front-running](#front-running-a-lesson-in-mev)) |
| Shared mutable state | One contract holds everyone's state; one bug hits all users | State lives in individual boxes; checking a box means reading that box's script |

In ErgoFlip this means:
- **One box, one rule.** Both stakes sit in one box. Only the matching side's key can spend it, and only after
  the secret is revealed. There is no balance table to corrupt and no withdraw function to re-enter.
- **The house signs first.** The house signs its inputs for both versions before the player picks, so it cannot
  back out of a game once it is in a block. Its signature covers every output, so the player cannot change the amounts.
- **The player sees exactly what they sign.** `checkOffer` runs before Nautilus opens.
- **Ids are known in advance.** Game boxes are looked up by ids computed before the tx is sent, so a box someone
  crafts at the contract address is ignored.
- **Storage rent instead of a timeout.** The contract needs no expiry path.

**Network level: Ethereum is stronger.**
- **Cost of a 51% attack:** proof of stake worth tens of billions of USD, against Ergo's much smaller proof-of-work
  hash power. Rewriting a few Ergo blocks is far cheaper. The reveal waits for 1 block, which is fine for small bets.
  A reorg after the reveal would let the loser broadcast the other pre-signed version, so **wait more blocks as the
  max bet grows**.
- **Battle-testing:** Ethereum has far more audits, verification tools and years of real attacks behind its stack.
- **Infrastructure:** fewer public Ergo nodes, so run your own (the server trusts the node it queries).

**Cost of eUTXO:**
- **Box contention:** a box is spent once, so concurrent offers on the same house box conflict. Hence
  `ergoflip:split` and random box picking.
- **Shared-state dApps** (AMMs, lending) are harder to design.

## Front-running: a lesson in MEV

MEV is usually explained as bots sandwiching DEX swaps. Building this game showed a broader rule: **anyone who can see
pending data and send a conflicting transaction has MEV power, including the "honest" party.** eUTXO stops others from
changing what your transaction does; it does not stop the owner of one of its inputs from making it invalid.

**The gap in ErgoFlip.** The game tx spends the house's stake box and the player's boxes. Before it is in a block:

1. The house has already signed its stake for both HEAD and TAIL, so it cannot refuse to play.
2. The player's tx sits in the mempool for about one block (~2 min), and **R4 shows the pick in plain sight**.
3. The house knows its own side (it holds the secret), so it knows at once whether it is about to lose.
4. It could then send a different tx spending **its own stake box** (back to itself, with a higher fee) and try to get
   it mined first. A box can be spent once, so if that tx wins the race, the player's game tx becomes invalid.

Nobody is robbed: the player's ERG never leaves their wallet. But the house could cancel only the games it would lose,
so over many games the odds would quietly stop being 50/50. It is a race, not a sure thing: it depends on which tx
the miners include first.

**Who can and cannot do it.**
- **The house can try**, because only it knows the side and only it can sign its stake box.
- **The player cannot** turn it around: they do not know the side until the game box is in a block.
- **Third parties cannot**: they can neither spend the house's box nor change the player's tx.

**It leaves a trace.** A house stake box spent by anything other than its game tx while an offer was open is visible on
the explorer to anyone. The code in this repo never does this (the server only withdraws house wins, see
`app/Commands/Settle.php`), and it is open source, but a contract-level guarantee would be better than "trust the code".

**Why it is not fixed.** ErgoFlip is a demo of ErgoScript, and its value is a contract simple enough to read in a
minute (see [Game contract](#game-contract)). Every fix below makes that contract much bigger, so the gap is
**deliberately left open** and documented instead. Only play with small amounts.

**Possible fixes**, for a real-money version:
- **Player commitment (two-sided commit-reveal):** R4 holds `blake2b256(salt ++ pick)` instead of the pick, and the
  player reveals it afterwards. The mempool then shows nothing useful. The cost is an extra step for the player and a
  timeout path (if the player loses and never reveals, the house must be able to take the box after a deadline).
- **Lock the house stake:** keep the house's stake boxes in a contract that, until a deadline, can only be spent into a
  valid game box. The house can then no longer cancel a pending game. The cost is a more complex contract and wallet.
- **Private submission** to miners hides the pick from the public mempool, but only moves the trust to the miner.

Takeaways: guarantees start at the block, not at "sent"; and a commitment protects only the side that made it.

## Stack

- [CodeIgniter 4](https://codeigniter.com) (PHP 8.5+), Tailwind CSS + [daisyUI](https://daisyui.com) (retro theme), [Alpine.js](https://alpinejs.dev)
- [ergo_php](https://github.com/dungvn3000/ergo_php) (Composer package from GitHub): Ergo wallet CLI on [Fleet SDK](https://github.com/fleet-sdk/fleet) with a PHP wrapper, used for the house wallet and its multi-party signing (`build --sign`)
- [Fleet SDK](https://github.com/fleet-sdk/fleet) in the browser (player transactions)
- Nautilus Wallet (EIP-12 dApp connector) for players
- Tabler Icons (licensed), Web Audio sound effects, pixel-art coin generated by `bin/pixel-coin.php`

## Requirements

- PHP 8.5+ with `ext-sodium` (blake2b) and `ext-gd` (only for `bin/pixel-coin.php`); `composer install` and Composer's platform check refuse older versions
- Node.js 22+ (ergo_php CLI; it refuses Node < 21, which would round token amounts above 2^53), or its compiled single-file binary. Debian 13 ships Node 20: use the NodeSource `node_22.x` repo
- An Ergo node with the extra index enabled (`isExplorer = true`), default `https://sv1.erg.vn`
- A funded **house wallet** (mnemonic), able to cover the max bet

## Setup

```bash
composer install   # also installs ergo_php from GitHub and runs npm ci in vendor/dungvn3000/ergo_php (its CLI)
cp env .env
```

ergo_php is locked to a commit in `composer.lock`: `composer update dungvn3000/ergo_php` moves it to the latest `main`.

Edit `.env`:

```ini
CI_ENVIRONMENT = development          # production when live

# ERGO_CLI = /path/to/ergo-wallet.mjs   # default vendor/dungvn3000/ergo_php/ergo-wallet.mjs; or ergo_php's compiled binary
ERGO_NETWORK = mainnet                 # or testnet
ERGO_NODE_URL = https://sv1.erg.vn     # several, comma-separated = failover (a node down or failing is skipped)
HOUSE_MNEMONIC = "fifteen words ..."   # house wallet; create one with: node ergo-wallet.mjs new
GAME_MAX_BET = 1000000000              # nanoERG (1 ERG); min bet is 0.01 ERG
THROTTLE_START_PER_MIN = 10            # per-IP limit on /api/start (spawns node processes); 0 = off
THROTTLE_API_PER_MIN = 120             # per-IP limit on /api/state and /api/reveal; 0 = off

# app.baseURL = 'https://your-domain/' # needed for canonical URLs, sitemap and social cards
```

Front-end assets (CSS, vendor JS, fonts) are self-hosted and committed in `public/`, so the server needs only PHP.
After changing classes in the views or bumping a front-end package, rebuild them:

```bash
npm install
npm run build        # public/css/app.css, public/js/vendor/*.js, public/fonts/*.woff2
```

A Content-Security-Policy is sent on every page (`Config\App::$CSPEnabled`, rules in `app/Config/ContentSecurityPolicy.php`):
only same-origin scripts, styles, fonts, images and API calls; inline scripts carry the per-request nonce
(`{csp-script-nonce}`); no framing (`frame-ancestors 'none'`), no plugins. `'unsafe-eval'` is allowed because Alpine's
standard build evaluates `x-` attribute expressions with `new Function`. Adding any external resource means adding it
there too.

Run locally:

```bash
php -S 127.0.0.1:8080 -t public public/index.php
```

Open http://localhost:8080, connect Nautilus and play.

## House wins: settle cron

`php spark ergoflip:settle` is the **only** place the house withdraws: the page's reveal records a house win but never
withdraws, so there is never a second withdrawer racing it. For every saved round whose game box is in a block, the cron
takes it when the house won (or records the player win, which then waits for the player's claim). It also retries
withdraws that failed, re-sends a withdraw that dropped out of the mempool (node restart, eviction), and marks a round
`settledAt` once its withdraw is in a block. Only one run at a time: an overlapping run exits. Without this cron the
house never collects its wins.

Run every `php spark ergoflip:*` command, cron or by hand, **as the web server's user** (e.g. `www-data`): round files
and `writable/rounds/` are owner-only (0600 / 0700). Run as root, a command can create files or the folder owned by
root, and the web app then fails to read or write them (`/api/start`, reveal). Install the cron in that user's crontab
(`sudo crontab -u www-data -e`) and run manual commands with `sudo -u www-data php spark …`.

```cron
# crontab of the web server user (sudo crontab -u www-data -e)
# every 5 minutes: take the house wins (the only place the house withdraws)
*/5 * * * * cd /path/to/ergoflip && php spark ergoflip:settle >> writable/logs/settle.log 2>&1
```

### Operator mails

With `NOTIFY_EMAIL` set in `.env`, the settle cron mails the operator: one digest per run of the games settled since
the last run (player or house win, pick, coin, bet, game tx; each game mailed once), and a "house funds low" alert when
the house cannot take a max bet even by combining its boxes (at most every 6 hours while it lasts; boxes only too
small to take one alone just print a split hint in the cron output). SMTP comes from CodeIgniter's `email.*`
settings (see `env`; for Gmail use an App Password). A failed send is retried on the next run. The first run with mails
on only marks past games as notified.

## House wallet: split into boxes

Each game spends one house box, picked at random among the boxes that cover the bet. With a single big box, concurrent
players' offers collide (only the first one submitted goes through). Split the house wallet into equal boxes, each a bit
above `GAME_MAX_BET`, so several games can run at once:

```bash
php spark ergoflip:house                             # house address (to fund it), balance, boxes ready for a max bet
php spark ergoflip:split --dry-run                   # show what it would do
php spark ergoflip:split                             # boxes of GAME_MAX_BET + 0.05 ERG, at most 20
php spark ergoflip:split --size 1.05 --max-boxes 30
php spark ergoflip:split --if-below 5                # only when fewer than 5 boxes can cover the max bet
```

One transaction, one network fee (0.0011 ERG) whatever the number of boxes. Boxes used by offers made in the last hour
are left alone, so players with an open offer are not cut off. Tokens in the house wallet are never touched.

### Cron

Box sizes drift as games settle (a player win shrinks a house box, a house win adds a small one). Let cron re-split when
few boxes can still cover the max bet; it does nothing otherwise:

```cron
# every hour: re-split the house wallet when fewer than 5 boxes can cover the max bet
0 * * * * cd /path/to/ergoflip && php spark ergoflip:split --if-below 5 >> writable/logs/split.log 2>&1
```

`php spark` reads the same `.env` as the web app. If cron's environment differs from your shell (PATH to `node`, PHP
version), use absolute paths, e.g. `/usr/bin/php`, and set `NODE_BIN` / `ERGO_CLI` in `.env`.

## Tests

End-to-end test against ergo_php's fake node, from an ergo_php checkout with `npm install` done (`../ergo_php`, or
`ERGO_PHP_DIR`; it needs ergo_php's dev packages) (every transaction is verified with sigmastate; no network, no real ERG).
It starts the app, plays several rounds as house and player, and checks balances, the contract, CSRF, crafted boxes,
bet changes (no cancel transaction, old offers stay settleable), `ergoflip:split`, `ergoflip:settle`, the per-IP rate
limit, and that secrets never reach the session:

```bash
node tests/e2e-fake-node.mjs
```

## Project layout

| Path | What |
|---|---|
| `app/Controllers/Game.php` | API (`state`, `start`, `reveal`), game contract, round storage, robots/sitemap |
| `app/Libraries/House.php` | House wallet and settings from `.env` (shared by the controller and commands) |
| `app/Libraries/Offer.php` | House offers: box picking + ergo_php `build --sign` |
| `app/Commands/SplitHouse.php` | `php spark ergoflip:split`: split the house wallet into equal boxes |
| `app/Commands/HouseInfo.php` | `php spark ergoflip:house`: house address, balance and boxes |
| `app/Libraries/Notifier.php` | Operator mails (SMTP, or `NOTIFY_OUTBOX` file in development) |
| `app/Commands/Settle.php` | `php spark ergoflip:settle`: takes every house win (the only withdrawer) |
| `app/Filters/Throttle.php` | Per-IP rate limit on the API (`throttle:start`, `throttle:api`) |
| `app/Views/game.php` | Game page (Alpine app: Nautilus, offers, reveal polling, claim) |
| `app/Views/how.php` | How it works page |
| `app/Views/_head.php`, `_footer.php` | Shared head (SEO, styles) and footer |
| `bin/pixel-coin.php` | Draws the pixel-art coin faces |
| `public/js/flip-tx.js` | Player side: completes an offer with Nautilus proofs, builds the claim |
| `public/js/sfx.js` | Coin sounds (Web Audio) |
| `resources/` | Sources of the built assets: `css/app.css` (Tailwind + daisyUI + fonts), `js/` vendor entries |
| `public/css`, `public/js/vendor`, `public/fonts` | Built, self-hosted assets (`npm run build`) |
| `writable/rounds/` | Saved rounds **including house secrets** (git-ignored, back it up) |
| `tests/e2e-fake-node.mjs` | End-to-end test |

## Go-live checklist

- [ ] `CI_ENVIRONMENT = production` (development shows the debug toolbar and detailed errors)
- [ ] Web root is `public/` only; `.env` and `writable/` are not reachable over HTTP
- [ ] `app.baseURL` set to the real domain (`https://…`) and a TLS certificate installed. In production HTTPS is forced automatically: HTTP is redirected with HSTS and cookies are `secure` (override only via `app.forceGlobalSecureRequests` / `cookie.secure` in `.env`)
- [ ] Behind a reverse proxy / CDN: set `Config\App::$proxyIPs` so rate limits see the client IP, not the proxy's
- [ ] `HOUSE_MNEMONIC` protected (file permissions or a secret manager); house wallet funded for `GAME_MAX_BET`
- [ ] `writable/rounds/` backed up: a lost secret locks its game box for good
- [ ] House wallet split into boxes (`php spark ergoflip:split`) and both cron entries installed (`ergoflip:settle`, `ergoflip:split --if-below`) in the **web server user's** crontab; never run `php spark ergoflip:*` as root
- [ ] Use the compiled `ergo-wallet` binary
- [ ] `npm run check:assets` passes: the committed CSS/JS/fonts match their sources (run `npm run build` after any view/CSS change)

## Author

Made by [@dungvn3000](https://x.com/dungvn3000).

## License

[MIT](LICENSE). Parts derived from the CodeIgniter 4 app starter keep their MIT notice (included in `LICENSE`).
