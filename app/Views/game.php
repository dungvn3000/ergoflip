<!doctype html>
<html lang="en" data-theme="retro">
<head>
    <?= view('_head', [
        'title'       => 'ErgoFlip — Provably fair coin flip on Ergo',
        'description' => 'Flip a coin against the house on the Ergo blockchain. Bet ERG with your Nautilus wallet: both stakes go into one smart-contract box and the winner takes all.',
        'path'        => '',
        'jsonld'      => [
            '@type'               => 'WebApplication',
            'name'                => 'ErgoFlip',
            'url'                 => site_url(),
            'description'         => 'Provably fair coin flip game on the Ergo blockchain, played with the Nautilus wallet.',
            'applicationCategory' => 'GameApplication',
            'operatingSystem'     => 'Web browser with the Nautilus Wallet extension',
            'image'               => base_url('img/og-banner.jpg'),
        ],
    ]) ?>
    <script type="importmap" {csp-script-nonce}>
    {
        "imports": {
            "alpinejs": "<?= asset('js/vendor/alpine.js') ?>",
            "@fleet-sdk/core": "<?= asset('js/vendor/fleet-core.js') ?>",
            "@fleet-sdk/serializer": "<?= asset('js/vendor/fleet-serializer.js') ?>"
        }
    }
    </script>
</head>
<body class="min-h-screen bg-base-200">
<noscript>
    <div class="max-w-3xl mx-auto p-4"><div class="pixel-box bg-base-100 p-5 text-xl">
        ErgoFlip is a provably fair coin flip on the Ergo blockchain. It needs JavaScript and the Nautilus wallet extension.
        <a class="link" href="<?= site_url('how-it-works') ?>">See how it works</a>.
    </div></div>
</noscript>
<main x-data="game" x-cloak class="max-w-3xl mx-auto p-4 space-y-6">
    <header class="flex flex-wrap items-center justify-between gap-x-6 gap-y-3 pt-2">
        <h1 class="font-pixel text-lg sm:text-2xl flex items-center gap-3 tracking-tight">
            <img src="<?= base_url('img/coin-head.png') ?>" alt="" class="w-8 h-8"> ERGOFLIP
            <span class="sr-only"> — provably fair coin flip on the Ergo blockchain</span>
        </h1>
        <div class="flex flex-wrap items-center gap-3">
            <a class="pixel-btn btn btn-sm bg-base-100" href="<?= site_url('how-it-works') ?>"><?= icon('info-circle', 'w-4 h-4') ?> HOW IT WORKS</a>
            <a class="pixel-btn btn btn-sm bg-base-100" href="<?= site_url('stats') ?>"><?= icon('chart-bar', 'w-4 h-4') ?> STATS</a>
            <button class="pixel-btn btn btn-sm bg-base-100" @click="$refs.contract.showModal()"><?= icon('file-code', 'w-4 h-4') ?> CONTRACT</button>
            <button class="pixel-btn btn btn-sm btn-square bg-base-100" @click="toggleMute()" :aria-label="muted ? 'Sound on' : 'Sound off'" :title="muted ? 'Sound on' : 'Sound off'" ><span x-show="!muted"><?= icon('volume') ?></span><span x-show="muted"><?= icon('volume-off') ?></span></button>
            <span class="font-pixel text-[0.6rem] px-2 py-1 border-2 border-base-content uppercase" x-text="s.network || '…'"></span>
        </div>
    </header>

    <div role="alert" class="pixel-box alert alert-error bg-red-700 text-white text-lg" x-show="error">
        <span class="flex items-center gap-2"><?= icon('alert-triangle', 'w-6 h-6') ?><span x-text="error"></span></span>
        <button class="btn btn-sm btn-ghost rounded-none text-white" @click="error = ''" aria-label="Close"><?= icon('x') ?></button>
    </div>

    <!-- Wallet -->
    <section class="pixel-box bg-base-100 p-5">
        <template x-if="!address">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <p class="text-xl">Connect your Nautilus wallet to play. Bets sit in a contract: the server never holds your funds.</p>
                <button class="pixel-btn btn btn-primary" @click="connect()" :disabled="busy"><?= icon('wallet', 'w-4 h-4') ?> CONNECT</button>
            </div>
        </template>
        <template x-if="address">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="min-w-0">
                    <div class="uppercase opacity-70 flex items-center gap-1"><?= icon('wallet', 'w-5 h-5') ?> Nautilus wallet</div>
                    <div class="font-pixel text-lg sm:text-xl my-1"><span x-text="erg(balance)"></span> ERG</div>
                    <div class="font-mono text-sm truncate opacity-70" x-text="address"></div>
                </div>
                <div class="flex gap-2">
                    <button class="pixel-btn btn btn-sm bg-base-100" @click="refresh()" :disabled="busy" aria-label="Refresh" title="Refresh"><?= icon('refresh', 'w-4 h-4') ?></button>
                    <button class="pixel-btn btn btn-sm bg-base-100" @click="disconnect()" :disabled="busy" title="Disconnect to use another wallet"><?= icon('logout', 'w-4 h-4') ?> DISCONNECT</button>
                </div>
            </div>
        </template>
    </section>

    <!-- Game -->
    <section class="pixel-box bg-base-100 p-6" x-show="address">
        <div class="flex flex-col items-center text-center gap-5">
            <div style="perspective: 800px">
                <div class="coin relative" :class="waiting && 'spinning'" :style="!waiting && `transform: rotateY(${face === 'TAIL' ? 180 : 0}deg)`">
                    <div><img src="<?= base_url('img/coin-head.png') ?>" alt="HEAD side: Ergo logo" class="w-full h-full drop-shadow-[6px_6px_0_rgba(0,0,0,0.35)]"></div>
                    <div class="tail"><img src="<?= base_url('img/coin-tail.png') ?>" alt="TAIL side: ERG" class="w-full h-full drop-shadow-[6px_6px_0_rgba(0,0,0,0.35)]"></div>
                </div>
            </div>

            <div x-show="step" role="status" class="w-full max-w-md border-4 border-dashed border-base-content bg-base-200 p-3 text-left text-xl">
                <span class="blink"><?= icon('chevron-right', 'w-5 h-5 -mt-1') ?></span> <span x-text="step"></span>
                <div x-show="joined?.txId && waiting"><a class="link" x-effect="$el.href = tx(joined?.txId)" target="_blank" rel="noopener">View your transaction</a></div>
            </div>

            <template x-if="!s.round && !claim">
                <div class="w-full max-w-sm space-y-4">
                    <label class="block text-left" for="bet">
                        <span class="flex justify-between"><span class="uppercase">Bet (ERG)</span><span x-show="s.maxBet"><button type="button" class="link" @click.prevent="bet = String(s.minBet / 1e9); error = ''" x-text="`min ${erg(s.minBet)}`" title="Bet the minimum"></button> <span class="opacity-70">·</span> <button type="button" class="link" @click.prevent="bet = String(s.maxBet / 1e9); error = ''" x-text="`max ${erg(s.maxBet)}`" title="Bet the maximum"></button></span></span>
                        <input id="bet" @input="error = ''" type="number" class="input w-full rounded-none border-4 border-base-content font-pixel text-sm mt-1" x-model="bet" :min="erg(s.minBet)" :max="erg(s.maxBet)" step="0.01">
                    </label>
                    <button class="pixel-btn btn btn-primary btn-lg w-full" @click="start()" :disabled="busy">
                        <span class="loading loading-spinner" x-show="starting"></span> NEW GAME
                    </button>
                    <p class="opacity-70 leading-tight">The house picks a side, commits to it and pre-signs its stake. You pick next; both stakes go into one box.</p>
                </div>
            </template>

            <template x-if="s.round">
                <div class="w-full max-w-md space-y-4">
                    <div class="grid grid-cols-2 border-4 border-base-content">
                        <div class="p-3 border-r-4 border-base-content"><div class="uppercase opacity-70">Bet</div><div class="font-pixel text-base mt-1" x-text="erg(s.round.price)"></div></div>
                        <div class="p-3"><div class="uppercase opacity-70">Win pays</div><div class="font-pixel text-base mt-1" x-text="erg(2 * s.round.price - fee)"></div></div>
                    </div>
                    <div class="text-base break-all opacity-80 leading-tight">House commitment (goes into R5 of the game box): <span class="font-mono text-xs" x-text="s.round.answerHash"></span></div>
                    <div class="text-lg" :class="offerOk() ? 'text-success' : 'text-error'">
                        <span x-show="offerOk()"><?= icon('circle-check', 'w-5 h-5 -mt-1') ?> Both offers checked: published contract, your pick, your key, you pay bet + fee</span>
                        <span x-show="!offerOk()"><?= icon('circle-x', 'w-5 h-5 -mt-1') ?> Do not play: <span x-text="offerProblem()"></span></span>
                        <button class="link" @click="$refs.contract.showModal()">view</button>
                    </div>
                    <div class="grid grid-cols-2 gap-4" x-show="!waiting">
                        <button class="pixel-btn btn h-auto py-4 flex-col gap-2 bg-base-100 hover:bg-warning" @click="flip('HEAD')" :disabled="busy"><img src="<?= base_url('img/coin-head.png') ?>" alt="" class="w-16 h-16">HEAD</button>
                        <button class="pixel-btn btn h-auto py-4 flex-col gap-2 bg-base-100 hover:bg-warning" @click="flip('TAIL')" :disabled="busy"><img src="<?= base_url('img/coin-tail.png') ?>" alt="" class="w-16 h-16">TAIL</button>
                    </div>
                    <button class="btn btn-ghost w-full uppercase" x-show="!waiting" @click="cancel()" :disabled="busy">Cancel</button>
                </div>
            </template>

            <template x-if="claim">
                <div class="w-full max-w-sm space-y-3">
                    <div class="font-pixel text-success text-sm">YOU WIN!</div>
                    <p>Sign the prize claim in Nautilus.</p>
                    <button class="pixel-btn btn btn-success w-full" @click="claimPrize()" :disabled="busy">CLAIM PRIZE</button>
                </div>
            </template>

            <div x-show="last && !claim" class="w-full max-w-sm">
                <div class="font-pixel text-base" :class="last?.won ? 'text-success' : 'text-error'" x-text="last?.won ? 'YOU WIN!' : 'GAME OVER'"></div>
                <div class="text-xl mt-1" x-text="last && (last.won ? `+${erg(last.bet - 2 * fee)} ERG` : `The coin landed ${last.coin}`)"></div>
            </div>
        </div>
    </section>

    <!-- History (this browser) -->
    <section class="pixel-box bg-base-100 p-5" x-show="history.length">
        <h2 class="font-pixel text-sm mb-3">HIGH SCORES</h2>
        <div class="overflow-x-auto">
            <table class="table text-lg">
                <thead class="text-base uppercase"><tr><th>You</th><th>Coin</th><th>Bet</th><th>Result</th><th>Proof</th></tr></thead>
                <tbody>
                <template x-for="h in history" :key="h.gameTx || h.createTx">
                    <tr>
                        <td x-text="h.choice"></td>
                        <td x-text="h.coin"></td>
                        <td x-text="erg(h.bet)"></td>
                        <td><span class="font-pixel text-[0.6rem] px-2 py-1 border-2" :class="h.won ? 'border-success text-success' : 'border-error text-error'" x-text="h.won ? 'WIN' : 'LOSE'"></span></td>
                        <td class="space-x-2">
                            <a x-show="h.gameTx || h.joinTx" class="link" x-effect="$el.href = tx(h.gameTx || h.joinTx)" target="_blank" rel="noopener">game</a>
                            <template x-for="id in h.payTxs"><a class="link" x-effect="$el.href = tx(id)" target="_blank" rel="noopener">payout</a></template>
                            <button class="link" @click="verify = h; $refs.verify.showModal()">secret</button>
                        </td>
                    </tr>
                </template>
                </tbody>
            </table>
        </div>
    </section>

    <dialog x-ref="contract" class="modal">
        <div class="modal-box pixel-box max-w-3xl space-y-3">
            <h3 class="font-pixel text-sm">GAME CONTRACT</h3>
            <p class="leading-tight">Every game box is locked by this ErgoScript. Compile it and you get the ergoTree shown, which is what the game box in your offer uses.</p>
            <pre class="bg-base-200 border-4 border-base-content p-3 overflow-x-auto font-mono text-sm leading-snug" x-text="s.contract?.script"></pre>
            <div class="break-all">
                <div class="uppercase opacity-70">P2S address</div>
                <a class="link font-mono text-sm" x-effect="$el.href = addressUrl(s.contract?.address)" target="_blank" rel="noopener" x-text="s.contract?.address"></a>
            </div>
            <div class="break-all">
                <div class="uppercase opacity-70">ergoTree</div>
                <div class="font-mono text-xs" x-text="s.contract?.ergoTree"></div>
            </div>
            <ul class="list-disc pl-5 leading-tight">
                <li>R4 = your pick, R5 = house commitment, R6 = house key, R7 = your key.</li>
                <li>To open the box the spender must reveal side + secret matching R5, and the side must be HEAD or TAIL.</li>
                <li>Then only the winner's key can sign: yours if your pick equals the side, else the house's.</li>
                <li>No timeout: an unclaimed box eventually goes to storage rent.</li>
            </ul>
            <div class="modal-action"><form method="dialog"><button class="pixel-btn btn">CLOSE</button></form></div>
        </div>
    </dialog>

    <!-- result of a game, popped once it is known: congratulations (and the claim) or a word of comfort -->
    <dialog id="result" class="modal" aria-labelledby="result-title">
        <div class="modal-box pixel-box text-center space-y-3">
            <template x-if="last?.won">
                <div class="space-y-3">
                    <span class="text-warning"><?= icon('trophy', 'w-16 h-16') ?></span>
                    <h3 id="result-title" class="font-pixel text-success text-lg">CONGRATULATIONS!</h3>
                    <p>The coin landed <b x-text="last.coin"></b>, just as you picked.</p>
                    <p class="text-2xl font-bold" x-text="`+${erg(last.bet - 2 * fee)} ERG`"></p>
                    <p class="opacity-70" x-show="claim">Claim your prize now, or any time later: it stays yours.</p>
                </div>
            </template>
            <template x-if="last && !last.won">
                <div class="space-y-3">
                    <span class="text-success"><?= icon('clover', 'w-16 h-16') ?></span>
                    <h3 id="result-title" class="font-pixel text-error text-lg">SO CLOSE!</h3>
                    <p>The coin landed <b x-text="last.coin"></b><span x-show="last.choice">, you picked <b x-text="last.choice"></b></span>.</p>
                    <p>Every flip is a fresh 50/50. Better luck on the next one!</p>
                </div>
            </template>
            <div class="modal-action justify-center">
                <form method="dialog" class="flex gap-2">
                    <button class="pixel-btn btn btn-success" x-show="last?.won && claim" @click="claimPrize()">CLAIM PRIZE</button>
                    <button class="pixel-btn btn" x-text="last?.won && claim ? 'LATER' : (last?.won ? 'NICE!' : 'PLAY AGAIN')"></button>
                </form>
            </div>
        </div>
        <form method="dialog" class="modal-backdrop"><button aria-label="Close">close</button></form>
    </dialog>

    <dialog x-ref="verify" class="modal">
        <div class="modal-box pixel-box space-y-2 break-all">
            <h3 class="font-pixel text-sm">VERIFY</h3>
            <p>R5 of the game box = <code>blake2b256(secret ++ side)</code></p>
            <p>secret: <code class="text-base" x-text="verify?.secret"></code></p>
            <p>side: <code x-text="verify?.coin"></code> = byte <code x-text="verify?.coin === 'HEAD' ? '0x01' : '0x00'"></code></p>
            <p>hash: <code class="text-base" x-text="verify?.answerHash"></code></p>
            <p class="opacity-70">The contract only opens the box when secret + side match this hash, so the house cannot change its side after you pick.</p>
            <div class="modal-action"><form method="dialog"><button class="pixel-btn btn">CLOSE</button></form></div>
        </div>
    </dialog>
    <?= view('_footer') ?>
</main>

<script type="module" {csp-script-nonce}>
import Alpine from "alpinejs";
import { completeOffer, buildClaim, checkOffer, FEE } from "<?= asset('js/flip-tx.js') ?>";
import { play, unlock } from "<?= asset('js/sfx.js') ?>";

const CSRF = <?= json_encode(csrf_hash()) ?>;
const store = { get: (k, d) => JSON.parse(localStorage.getItem(`ergoflip.${k}`) ?? 'null') ?? d, set: (k, v) => localStorage.setItem(`ergoflip.${k}`, JSON.stringify(v)) };
// Alpine state is made of Proxies, which Nautilus' postMessage cannot clone
const plain = (o) => JSON.parse(JSON.stringify(o));

Alpine.data('game', () => ({
    s: {}, bet: '0.01', busy: false, starting: false, step: '', muted: store.get('muted', false), joined: store.get('joined', null), error: '', waiting: false, face: 'HEAD', last: null, verify: null,
    address: '', addresses: [], balance: null, fee: Number(FEE), history: store.get('history', []), claim: store.get('claim', null),

    async init() {
        await this.run(async () => { this.s = await this.api('state'); });
        // reconnect after reload: Nautilus injects ergoConnector a moment after page scripts run, so wait for it
        for (let i = 0; i < 30 && !window.ergoConnector?.nautilus; i++) await new Promise((r) => setTimeout(r, 100));
        if (store.get('connected') || await window.ergoConnector?.nautilus?.isConnected?.()) await this.connect();
        // a game submitted earlier (even from a lost session): ask for its result by its commitment
        if (this.joined) this.poll();
    },
    play(name) { if (!this.muted) play(name).catch((e) => console.warn('[ergoflip] sound', e)); },
    toggleMute() { this.muted = !this.muted; store.set('muted', this.muted); if (!this.muted) { unlock(); this.play('land'); } },
    erg(n) { return n == null ? '…' : (Number(n) / 1e9).toLocaleString('en', { maximumFractionDigits: 9 }); },
    // ergexplorer.com picks testnet from its own localStorage (no testnet host to link to), so testnet links use the official explorer
    explorer(kind, id) { return this.s.network === 'testnet' ? `https://testnet.ergoplatform.com/en/${kind}/${id}` : `https://ergexplorer.com/${kind}/${id}`; },
    addressUrl(a) { return this.explorer('addresses', a); },
    // both versions must put the game box (OUTPUTS(0)) under the published contract, with the shown commitment in R5
    // both versions checked before any click (checkOffer: contract, 2 × bet, commitment, your pick in R4, your key in
    // R7, you pay exactly bet + fee, tokens back, usual fee); the first problem found, or null
    offerProblem() {
        const r = this.s.round, tree = this.s.contract?.ergoTree;
        if (!r || !tree || !this.address) return 'not loaded yet';
        for (const choice of ['HEAD', 'TAIL']) {
            const offer = r.offers?.[choice];
            const problem = offer ? checkOffer({ offer, choice, playerAddress: this.address, walletAddresses: this.addresses, contractTree: tree, answerHash: r.answerHash, price: r.price }) : 'missing';
            if (problem) return `${choice} offer: ${problem}`;
        }
        return null;
    },
    offerOk() { return this.offerProblem() === null; },
    tx(id) { return this.explorer('transactions', id); },

    async api(path, body) {
        const r = await fetch('<?= site_url('api') ?>/' + path, {
            method: body ? 'POST' : 'GET',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': CSRF, 'X-Requested-With': 'XMLHttpRequest' },
            body: body && JSON.stringify(body),
        });
        // 403 only comes from the CSRF filter: the session (and its token) expired, e.g. a tab left open for hours
        if (r.status === 403) throw Object.assign(new Error('Your session expired: reload the page.'), { status: 403 });
        const data = await r.json().catch(() => ({ error: `HTTP ${r.status}` }));
        if (!r.ok || data.error) throw Object.assign(new Error(data.error || data.message || `HTTP ${r.status}`), { status: r.status });
        return data;
    },
    async run(fn) {
        this.busy = true; this.error = '';
        // Nautilus rejects with {code, info}, not an Error
        try { return await fn(); } catch (e) { console.error('[ergoflip]', e); this.error = e?.message || e?.info || JSON.stringify(e); } finally { this.busy = false; }
    },

    connect() {
        return this.run(async () => {
            if (!window.ergoConnector?.nautilus) throw new Error('Nautilus Wallet (browser extension) is not installed');
            if (!await ergoConnector.nautilus.connect()) { store.set('connected', false); throw new Error('Nautilus refused the connection'); }
            this.address = await ergo.get_change_address();
            // Nautilus spreads ERG over many derived addresses: the bet may be paid from any of them (wins and change
            // still go to the change address)
            const used = await ergo.get_used_addresses().catch(() => []);
            this.addresses = [...new Set([this.address, ...used])].slice(0, 20);
            this.balance = await ergo.get_balance();
            store.set('connected', true);
            await this.loadClaims();
        });
    },
    // forget this wallet (to connect another one): a game already sent keeps being tracked by its id
    disconnect() {
        return this.run(async () => {
            try { await window.ergoConnector?.nautilus?.disconnect?.(); } catch (e) { console.warn('[ergoflip] disconnect', e); }
            this.address = ''; this.addresses = []; this.balance = null;
            this.claim = null; store.set('claim', null); // reloaded from the server when a wallet connects again
            store.set('connected', false);
        });
    },
    // unclaimed wins of this wallet, found by the server from its round files: claimable from any device or browser.
    // Also drops a stored claim the server no longer lists (claimed already, e.g. from another tab).
    async loadClaims() {
        if (!this.address) return;
        let claims = [];
        try { ({ claims } = await this.api('claims?address=' + encodeURIComponent(this.address))); }
        catch (e) { console.warn('[ergoflip] claims lookup', e); return; } // never blocks connecting the wallet
        // boxes claimed from this browser: our node may not have seen that claim yet and still list them
        const done = store.get('claimedBoxes', []);
        const open = claims.filter((c) => !c.claims.some((b) => done.includes(b.boxId)));
        const listed = (ids) => open.some((c) => c.claims.some((b) => ids.includes(b.boxId)));
        if (this.claim && !listed(this.claim.boxes.map((b) => b.boxId))) { this.claim = null; store.set('claim', null); }
        const c = open[0];
        if (!this.claim && c) { this.claim = { boxes: c.claims, side: c.coin, secret: c.secret, gameTx: c.gameTx }; store.set('claim', this.claim); }
    },
    refresh() { return this.run(async () => { this.balance = await ergo.get_balance(); this.s = await this.api('state'); }); },

    async start() {
        this.starting = true;
        this.step = 'The house is picking a side and pre-signing its stake…';
        await this.run(async () => {
            this.last = null;
            const v = Math.round(Number(this.bet) * 1e9); // checked here first: no server round trip for an out-of-range bet
            if (!(v >= this.s.minBet && v <= this.s.maxBet)) throw new Error(`Bet must be between ${this.erg(this.s.minBet)} and ${this.erg(this.s.maxBet)} ERG`);
            this.s.round = await this.api('start', { bet: String(this.bet), address: this.address, addresses: this.addresses.length ? this.addresses : [this.address] });
        });
        this.starting = false; this.step = '';
    },

    // walk away from this offer: nothing is sent on chain, the next NEW GAME gets a fresh one
    cancel() { return this.run(async () => { await this.api('cancel', {}); this.s.round = null; }); },

    async flip(choice) {
        unlock(); // inside the click: browsers only start audio from a user gesture
        this.play('toss');
        await this.run(async () => {
            const round = this.s.round;
            if (round.player !== this.address) throw new Error('This game was opened for another wallet, press Refresh');
            const problem = this.offerProblem();
            if (problem) throw new Error(`Not signing: ${problem}`);
            const offer = plain(round.offers[choice]);
            this.step = 'Sign the transaction in the Nautilus window (it may be behind your browser)…';
            // the house already signed its inputs of this version; Nautilus signs only the player's
            const mine = await ergo.sign_tx_inputs(offer.unsigned, offer.playerIndexes);
            // remembered BEFORE submitting: a submit error does not prove the tx was not broadcast
            this.joined = { answerHash: round.answerHash, choice };
            store.set('joined', this.joined);
            this.step = 'Submitting the transaction…';
            this.joined = { ...this.joined, txId: await ergo.submit_tx(completeOffer(offer, mine)) };
            store.set('joined', this.joined);
        });
        if (this.joined?.answerHash === this.s.round?.answerHash) this.poll(); else this.step = '';
    },

    // the server reveals only once the game box is in a block
    async poll() {
        if (this.waiting) return;
        this.waiting = true;
        const t0 = Date.now(), choice = this.joined?.choice ? ` ${this.joined.choice}` : '';
        const tick = setInterval(() => {
            const sec = Math.round((Date.now() - t0) / 1000);
            this.step = `You picked${choice}. Waiting for a block (usually ~2 min, ${Math.floor(sec / 60)}:${String(sec % 60).padStart(2, '0')} so far)…`;
        }, 1000);
        try {
            for (let notPlayed = 0, fails = 0; ; ) {
                let res;
                try {
                    res = await this.api('reveal', this.joined ? { answerHash: this.joined.answerHash } : {});
                    fails = 0; this.error = '';
                } catch (e) {
                    // only a definite answer ends the wait: no such game (400), the offer expired, no open game.
                    // Anything else (network, 5xx, 429) is retried; the game stays remembered for a reload.
                    if (e.status === 400 || /expired|No open game/.test(e.message)) throw e;
                    if (e.status === 403) { this.error = 'Your session expired: reload the page to see the result.'; return; } // CSRF token stale
                    fails++;
                    this.error = 'Connection problem, retrying…';
                    await new Promise((r) => setTimeout(r, Math.min(60000, 15000 * 2 ** (fails - 1))));
                    continue;
                }
                if (!res.pending) { this.step = 'The house is revealing…'; return this.settle(res); }
                // submit failed and the offer is still untouched after ~45 s: it was never broadcast, stop waiting
                // (with a txId we keep waiting: our node may simply not have seen it yet)
                notPlayed = res.open ? notPlayed + 1 : 0;
                if (res.open && !this.joined?.txId && notPlayed >= 3) { this.joined = null; store.set('joined', null); return; }
                await new Promise((r) => setTimeout(r, 15000));
            }
        } catch (e) { this.error = e.message; this.s.round = null; this.joined = null; store.set('joined', null); } finally { clearInterval(tick); this.waiting = false; this.step = ''; }
    },

    settle(res) {
        this.face = res.coin; this.last = res; this.s.round = null;
        this.joined = null; store.set('joined', null);
        this.play('land'); this.play(res.won ? 'win' : 'lose');
        const entry = { ...res, payTxs: res.houseTxs, claims: undefined };
        if (!this.history.some((h) => h.gameTx === res.gameTx)) { this.history = [entry, ...this.history].slice(0, 20); store.set('history', this.history); }
        if (res.won && res.claims.length) { // (already claimed: no box left to claim)
            // kept in localStorage until claimed: the secret is all the player needs to collect (no timeout, no rush)
            this.claim = { boxes: res.claims, side: res.coin, secret: res.secret, gameTx: res.gameTx };
            store.set('claim', this.claim); // the player presses CLAIM PRIZE when ready: no Nautilus window pops up by itself
        }
        // by id: $refs would resolve from the HEAD/TAIL button that called flip(), already gone with s.round
        this.$nextTick(() => document.getElementById('result').showModal()); // congratulations or comfort, once per result
    },

    async claimPrize() {
        this.step = 'You win! Sign the prize claim in the Nautilus window…';
        await this.run(async () => {
            const c = plain(this.claim), height = await ergo.get_current_height(), ids = [];
            for (const gameBox of c.boxes) {
                ids.push(await ergo.submit_tx(await ergo.sign_tx(buildClaim({ height, gameBox, to: this.address, side: c.side, secret: c.secret }))));
            }
            this.play('claim'); // the claim txs are submitted: the prize is on its way
            const h = this.history.find((x) => x.gameTx === c.gameTx);
            if (h) { h.payTxs = ids; store.set('history', this.history); }
            store.set('claimedBoxes', [...c.boxes.map((b) => b.boxId), ...store.get('claimedBoxes', [])].slice(0, 100));
            this.claim = null; store.set('claim', null);
            this.balance = await ergo.get_balance();
            await this.loadClaims(); // more unclaimed wins of this wallet, if any
        });
        this.step = '';
    },
}));

Alpine.start();
</script>
</body>
</html>
