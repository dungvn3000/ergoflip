// End-to-end self-check of the one-box coin flip: real app (php -S) + ergo_php CLI (`build --sign` for the house side) +
// public/js/flip-tx.js (player) against ergo_php's fake node, which verifies every submitted tx with sigmastate.
// Nautilus' sign_tx_inputs is stood in for by Fleet's Prover. No network, no real ERG.
// Run: node tests/e2e-fake-node.mjs   (ERGO_PHP_DIR defaults to ../ergo_php)
import { spawn, execFile, execFileSync } from "node:child_process";
import { createRequire, register } from "node:module";
import { resolve } from "node:path";
import { pathToFileURL } from "node:url";
import assert from "node:assert/strict";
import { readFileSync, writeFileSync, statSync, rmSync, readdirSync, existsSync, mkdtempSync } from "node:fs";
import { createHash } from "node:crypto";
import { tmpdir } from "node:os";
import { createServer } from "node:net";

const app = resolve(import.meta.dirname, "..");
const ergoPhp = resolve(process.env.ERGO_PHP_DIR ?? `${app}/../ergo_php`);
// flip-tx.js imports bare "@fleet-sdk/*" (import map in the browser): resolve them from ergo_php's node_modules
register("data:text/javascript," + encodeURIComponent(`
  export function resolve(spec, ctx, next) {
    return next(spec, spec.startsWith("@fleet-sdk/") ? { ...ctx, parentURL: ${JSON.stringify(pathToFileURL(`${ergoPhp}/package.json`).href)} } : ctx);
  }`));
const req = createRequire(`${ergoPhp}/package.json`);
const { ErgoAddress, TransactionBuilder, OutputBuilder } = await import(req.resolve("@fleet-sdk/core"));
const { ErgoHDKey, Prover } = await import(req.resolve("@fleet-sdk/wallet"));
const { SColl, SByte, SSigmaProp, SGroupElement } = await import(req.resolve("@fleet-sdk/serializer"));
const { buildClaim, completeOffer, checkOffer, toBox, FEE, SIDE } = await import(`${app}/public/js/flip-tx.js`);
const { startFakeNode } = await import(`${ergoPhp}/fake-node.mjs`);

const cli = `${ergoPhp}/ergo-wallet.mjs`;
const newWallet = () => JSON.parse(execFileSync("node", [cli, "new"]));
const house = newWallet();
const node = await startFakeNode();
// several house boxes: the offer has to pick enough of them
for (const v of [300_000_000, 200_000_000, 5_000_000_000]) node.fund(ErgoAddress.fromBase58(house.address).ergoTree, v);

const nodeApi = async (path, body) => (await fetch(node.url + path, body === undefined ? {} : { method: "POST", body, headers: { "content-type": "application/json" } })).json();
const unspent = (address) => nodeApi("/blockchain/box/unspent/byAddress?includeUnconfirmed=true&excludeMempoolSpent=true&limit=100", JSON.stringify(address));
const submit = async (tx) => {
  const r = await fetch(`${node.url}/transactions`, { method: "POST", body: JSON.stringify(tx) });
  return { ok: r.status === 200, body: await r.json() };
};
// async: the fake node lives in this process, a sync child would block it from answering the CLI
const houseCli = (...args) => new Promise((ok) => execFile("node", [cli, ...args], { env: { ...process.env, ERGO_MNEMONIC: house.mnemonic, ERGO_NODE_URL: node.url, ERGO_NETWORK: "mainnet" } }, (_, out) => ok(JSON.parse(out))));

// stand-in for Nautilus' EIP-12 API
const playerKey = ErgoHDKey.fromMnemonicSync(newWallet().mnemonic).deriveChild(0);
const ergo = {
  address: playerKey.address.encode(),
  height: async () => (await nodeApi("/info")).fullHeight,
  balance: async () => Number((await nodeApi("/blockchain/balance", JSON.stringify(ergo.address))).confirmed.nanoErgs),
  // sign_tx_inputs: proofs for the requested inputs only, as [{boxId, spendingProof}]
  signInputs: (unsigned, indexes) => { const s = new Prover().signTransaction(unsigned, [playerKey]); return indexes.map((n) => s.inputs[n]); },
  signAll: (unsigned) => new Prover().signTransaction(unsigned, [playerKey]),
};
node.fund(playerKey.address.ergoTree, 1_000_000_000);

// variables_order=EGPCS fills $_ENV from these vars, so CI's .env loader does not override them
// rate limits off for the long run; checked on their own at the end
// operator mails go to a temp file (NOTIFY_OUTBOX), never through SMTP
const outbox = `${tmpdir()}/ergoflip-outbox-${process.pid}.txt`;
process.on("exit", () => rmSync(outbox, { force: true }));
// fake games live in their own temp dir (ROUNDS_DIR): the real writable/rounds is never read, written or cleaned,
// even while someone plays on the local app during a run
const roundsDir = mkdtempSync(`${tmpdir()}/ergoflip-rounds-`);
const appEnv = { ...process.env, ROUNDS_DIR: roundsDir, CI_ENVIRONMENT: "development", ERGO_PHP_DIR: ergoPhp, ERGO_CLI: cli, ERGO_NETWORK: "mainnet", ERGO_NODE_URL: node.url, HOUSE_MNEMONIC: house.mnemonic, THROTTLE_START_PER_MIN: "0", THROTTLE_API_PER_MIN: "0", NOTIFY_EMAIL: "operator@example.invalid", NOTIFY_OUTBOX: outbox };
// a PHP dev server on a port the OS says is free, checked to be the one answering (a server that failed to bind would
// exit silently while an older one on that port answered: wrong env, wrong results)
async function startPhp(extra = {}, name = "server") {
  const port = await new Promise((ok) => { const s = createServer().listen(0, "127.0.0.1", () => { const p = s.address().port; s.close(() => ok(p)); }); });
  const proc = spawn("php", ["-d", "variables_order=EGPCS", "-S", `127.0.0.1:${port}`, "-t", "public", "public/index.php"], { cwd: app, env: { ...appEnv, ...extra }, stdio: "ignore" });
  process.on("exit", () => proc.kill());
  const url = `http://127.0.0.1:${port}`;
  for (let i = 0; ; i++) { try { await fetch(`${url}/robots.txt`, { redirect: "manual" }); break; } catch { if (i > 50) throw new Error(`${name} did not start`); await new Promise((r) => setTimeout(r, 200)); } }
  await new Promise((r) => setTimeout(r, 300));
  if (proc.exitCode !== null) throw new Error(`${name} exited (port ${port} taken?)`);
  return { proc, url };
}
const { url: base } = await startPhp({}, "server");
const sparkWith = (extra, ...args) => new Promise((ok) => execFile("php", ["-d", "variables_order=EGPCS", "spark", ...args], { cwd: app, env: { ...appEnv, ...extra } }, (e, out, err) => ok({ code: e?.code ?? 0, out: out + err })));
const spark = (...args) => sparkWith({}, ...args);

const jar = new Map();
let csrf = "";
async function call(path, body) {
  const cookie = [...jar].map(([k, v]) => `${k}=${v}`).join("; ");
  const r = await fetch(base + path, {
    method: body ? "POST" : "GET",
    headers: { cookie, "Content-Type": "application/json", "X-CSRF-TOKEN": csrf, "X-Requested-With": "XMLHttpRequest" },
    body: body && JSON.stringify(body),
  });
  for (const c of r.headers.getSetCookie()) { const [kv] = c.split(";"); const i = kv.indexOf("="); jar.set(kv.slice(0, i), kv.slice(i + 1)); }
  const text = await r.text();
  try { return { status: r.status, ...JSON.parse(text) }; } catch { return { status: r.status, html: text }; }
}
process.on("exit", () => {
  rmSync(roundsDir, { recursive: true, force: true });
  rmSync(`${app}/writable/cache/ergoflip_stats`, { force: true }); // stats cached while fake games existed
});
const start = (bet = "0.05") => call("/api/start", { bet, address: ergo.address });
const reveal = () => call("/api/reveal", {});
const complete = (offer) => completeOffer(offer, ergo.signInputs(offer.unsigned, offer.playerIndexes));
// what the page does on HEAD/TAIL: Nautilus signs the player's inputs of that version, merged with the house proofs
const play = async (round, choice) => {
  const offer = round.offers[choice];
  const res = await submit(complete(offer));
  assert.ok(res.ok, JSON.stringify(res.body));
  return offer;
};

// the token the browser uses is the one printed in the page (the CSRF cookie is HttpOnly)
const page = (await call("/")).html;
assert.match(page, /ErgoFlip/);
csrf = JSON.parse(page.match(/const CSRF = ("[^"]*")/)[1]);
// CSP: only the page's own scripts run (inline ones carry the per-request nonce), no framing
{
  const r = await fetch(base + "/");
  const csp = r.headers.get("content-security-policy") ?? "";
  const scriptSrc = csp.split(";").map((d) => d.trim()).find((d) => d.startsWith("script-src ")) ?? "";
  const nonce = scriptSrc.match(/'nonce-([^']+)'/)?.[1];
  assert.ok(nonce, `script-src has a nonce: ${csp}`);
  assert.doesNotMatch(scriptSrc, /unsafe-inline|\*|https?:/, "no inline or third-party scripts allowed");
  assert.match(csp, /frame-ancestors 'none'/);
  assert.match(csp, /object-src 'none'/);
  const html = await r.text();
  const inline = [...html.matchAll(/<script(?![^>]*\bsrc=)[^>]*>/g)].map((m) => m[0]);
  assert.ok(inline.length >= 3 && inline.every((t) => t.includes(`nonce="${nonce}"`)), `every inline script carries the nonce: ${inline}`);
}
const st = await call("/api/state");
assert.equal(st.network, "mainnet", JSON.stringify(st));
assert.equal(st.round, null);
assert.match(st.contract.script, /sigmaProp\(revealed\)/, "contract source is published");
assert.equal(st.contract.constants, undefined, "the script compiles without constants");

const noCsrf = await fetch(`${base}/api/start`, { method: "POST", headers: { "Content-Type": "application/json", cookie: `ci_session=${jar.get("ci_session")}` }, body: "{}" });
assert.notEqual(noCsrf.status, 200, "POST without CSRF token must fail");
assert.equal((await call("/api/start", { bet: "0.05", address: "nope" })).status, 400, "bad address");
assert.equal((await start("0.001")).status, 400, "bet below minimum");
{
  // P2PK only: a contract (P2S) address is refused before any node or CLI work
  const p2s = await call("/api/start", { bet: "0.05", address: st.contract.address });
  assert.equal(p2s.status, 400, JSON.stringify(p2s));
  assert.match(p2s.error ?? "", /Invalid wallet address/);
  const bad = await call("/api/start", { bet: "1.0000000001", address: ergo.address });
  assert.deepEqual([bad.status, bad.error], [400, "Invalid bet"], "more than 9 decimals");
}
// an over-long "address" is refused at once (base58 decoding of 50 KB would hold a PHP worker for tens of seconds)
{
  const t0 = Date.now();
  const long = "9".repeat(50_000);
  assert.equal((await call("/api/start", { bet: "0.05", address: long })).status, 400);
  assert.equal((await call(`/api/claims?address=${"9".repeat(6000)}`)).status, 400);
  assert.ok(Date.now() - t0 < 2000, `refused quickly (${Date.now() - t0} ms)`);
}
// malformed JSON types must give a JSON error, never CodeIgniter's debug page (it dumps $_SERVER, incl. HOUSE_MNEMONIC)
for (const body of [{ bet: "0.05", address: [] }, { bet: [], address: ergo.address }, { bet: { a: 1 }, address: 1 }]) {
  const r = await call("/api/start", body);
  assert.equal(r.status, 400, JSON.stringify(r));
  assert.ok(!r.html && !JSON.stringify(r).includes(house.mnemonic.split(" ")[0] + " " + house.mnemonic.split(" ")[1]), "no debug page, no mnemonic");
}

// only the 50 newest boxes of the (unauthenticated) player address are read: a dusty wallet gets a clear hint
{
  const dusty = ErgoHDKey.fromMnemonicSync(newWallet().mnemonic).deriveChild(0);
  for (let i = 0; i < 60; i++) node.fund(dusty.address.ergoTree, 1_000_000);
  const r = await call("/api/start", { bet: "0.05", address: dusty.address.encode() });
  assert.match(r.error ?? "", /too many small boxes/, JSON.stringify(r));
  node.fund(dusty.address.ergoTree, 1_000_000_000); // "send everything to yourself": one big, newest box
  const ok = await call("/api/start", { bet: "0.05", address: dusty.address.encode() });
  assert.equal(ok.status, 200, JSON.stringify(ok));
  assert.ok(ok.offers.HEAD.playerIndexes.length <= 50, "at most the 50 newest boxes");
}
await call("/api/reveal", {}); // leave no open offer in this session for the checks below

const BET = 50_000_000, fee = Number(FEE);
let expected = 1_000_000_000, wins = 0, gameAddress;
for (let i = 0; i < 4; i++) {
  const round = await start();
  assert.equal(round.status, 200, JSON.stringify(round));
  assert.equal(round.secret, undefined, "secret must not leak before reveal");
  assert.equal(round.side, undefined, "side must not leak before reveal");
  const { HEAD, TAIL } = round.offers;
  // Nautilus (ergo-lib) rejects [] where a map is expected; PHP turns {} into [] unless it keeps objects
  assert.doesNotMatch(JSON.stringify(round.offers), /"(additionalRegisters|extension)":\[\]/, "empty maps must stay {}");
  assert.notEqual(HEAD.txId, TAIL.txId);
  // what the page checks before signing (checkOffer), on both versions
  const ctx = (offer, choice) => ({ offer, choice, playerAddress: ergo.address, contractTree: st.contract.ergoTree, answerHash: round.answerHash, price: BET });
  for (const c of ["HEAD", "TAIL"]) assert.equal(checkOffer(ctx(round.offers[c], c)), null, `${c} offer passes checkOffer`);
  if (i === 0) {
    // a buggy or tampered offer must be refused, each for its reason
    const pkHex = (a) => SSigmaProp(SGroupElement(ErgoAddress.fromBase58(a).getPublicKeys()[0])).toHex();
    const playerTree = ErgoAddress.fromBase58(ergo.address).ergoTree, houseTree = ErgoAddress.fromBase58(house.address).ergoTree;
    const tamper = (f) => { const o = structuredClone(HEAD); f(o.unsigned, o); return checkOffer(ctx(o, "HEAD")) ?? ""; };
    assert.match(tamper((tx) => { tx.outputs[0].additionalRegisters.R4 = TAIL.unsigned.outputs[0].additionalRegisters.R4; }), /does not record your pick/);
    assert.match(tamper((tx) => { tx.outputs[0].additionalRegisters.R7 = pkHex(house.address); }), /not be payable to your wallet/);
    assert.match(tamper((tx) => {
      const change = tx.outputs.find((o) => o.ergoTree === playerTree);
      change.value = String(BigInt(change.value) - 10_000_000n);
      tx.outputs.push({ ...change, ergoTree: houseTree, value: "10000000" });
    }), /you would pay \d+ nanoERG instead of bet \+ fee/);
    assert.match(tamper((tx) => {
      const feeBox = tx.outputs.find((o) => o.ergoTree !== playerTree && o.ergoTree !== houseTree && o !== tx.outputs[0]);
      const houseChange = tx.outputs.find((o) => o.ergoTree === houseTree);
      feeBox.value = String(BigInt(feeBox.value) - 100_000n);
      houseChange.value = String(BigInt(houseChange.value) + 100_000n);
    }), /unexpected network fee/);
    assert.match(tamper((tx) => { tx.outputs[0].ergoTree = houseTree; }), /not under the published contract/);
    assert.match(tamper((_, o) => { o.playerIndexes = [...o.playerIndexes, o.unsigned.inputs.findIndex((b) => b.ergoTree === houseTree)]; }), /not exactly your boxes/);
    assert.match(tamper((tx) => { tx.inputs.find((b) => b.ergoTree === playerTree).assets = [{ tokenId: "c".repeat(64), amount: "5" }]; }), /tokens would not all come back/);
    assert.match(checkOffer(ctx(HEAD, "TAIL")) ?? "", /does not record your pick \(TAIL\)/, "HEAD version is not the TAIL pick");
  }
  assert.deepEqual(HEAD.unsigned.inputs.map((x) => x.boxId), TAIL.unsigned.inputs.map((x) => x.boxId), "both versions spend the same boxes");
  assert.equal(HEAD.unsigned.inputs.length - HEAD.playerIndexes.length, 1, "one house box covers the bet: picked alone");
  assert.equal((await start()).answerHash, round.answerHash, "open offer is reused");
  const saved = JSON.parse(readFileSync(`${roundsDir}/${round.answerHash}.json`, "utf8"));
  assert.deepEqual(saved.gameBoxIds, { HEAD: HEAD.signed.outputs[0].boxId, TAIL: TAIL.signed.outputs[0].boxId }, "game box ids known before play");
  assert.equal(saved.offers, undefined, "the round file keeps ids, not the full offer txs");
  assert.ok(statSync(`${roundsDir}/${round.answerHash}.json`).size < 4000, "round file stays small");
  // the session (dumped by CI's debug toolbar in development) must never hold the result
  const sess = readFileSync(`${app}/writable/session/ci_session${jar.get("ci_session")}`, "utf8");
  assert.ok(!sess.includes(saved.secret) && !/"?side"?/.test(sess), "secret/side must not be in the session");
  assert.equal(statSync(`${roundsDir}/${round.answerHash}.json`).mode & 0o777, 0o600, "round file is owner-only");
  assert.equal((await reveal()).pending, true, "not played yet");

  const choice = i % 2 ? "HEAD" : "TAIL";
  const offer = await play(round, choice);
  assert.equal((await submit(complete(round.offers[choice === "HEAD" ? "TAIL" : "HEAD"]))).ok, false, "only one version can be submitted");
  // ONE box holds both stakes
  gameAddress = ErgoAddress.fromErgoTree(offer.unsigned.outputs[0].ergoTree).encode();
  const games = (await unspent(gameAddress)).filter((b) => b.transactionId === offer.txId);
  assert.equal(games.length, 1);
  assert.equal(Number(games[0].value), 2 * BET);
  assert.equal((await reveal()).pending, true, "game box still in mempool: no reveal");
  node.mine();
  const res = await reveal();
  assert.equal(res.status, 200, JSON.stringify(res));
  assert.equal(res.won, res.coin === res.choice);
  assert.equal(res.choice, choice);
  assert.equal(res.gameTx, offer.txId);
  assert.equal(res.secret, saved.secret, "the secret was on disk before the offer went out");
  assert.equal(JSON.parse(readFileSync(`${roundsDir}/${round.answerHash}.json`, "utf8")).outcome, res.won ? "player" : "house");
  expected -= BET + fee;
  if (res.won) {
    const [gameBox] = res.claims;
    const hex = (s) => Buffer.from(s).toString("hex");
    const attempt = await houseCli("send", "--box", gameBox.boxId, "--to", house.address, "--amount", String(2 * BET - fee), "--reg", `R4=bytes:${hex(res.coin)}`, "--reg", `R5=bytes:${hex(res.secret)}`);
    assert.match(attempt.error ?? "", /^node 400/, `house must not take a player win: ${JSON.stringify(attempt)}`);
    assert.equal((await submit(ergo.signAll(buildClaim({ height: await ergo.height(), gameBox, to: ergo.address, side: res.coin, secret: "wrong" })))).ok, false, "wrong secret must fail");
    assert.ok((await submit(ergo.signAll(buildClaim({ height: await ergo.height(), gameBox, to: ergo.address, side: res.coin, secret: res.secret })))).ok);
    expected += 2 * BET - fee;
    wins++;
  } else {
    assert.equal(res.houseTxs.length, 0, "reveal never withdraws");
    await spark("ergoflip:settle"); // the one withdrawer
    assert.equal(JSON.parse(readFileSync(`${roundsDir}/${round.answerHash}.json`, "utf8")).houseTxs.length, 1, "the cron took the box");
  }
  node.mine();
}
assert.equal(await ergo.balance(), expected, "player balance");
console.log(`4 rounds ok (${wins} wins), player balance ${expected}`);

// a box crafted at the game address with our commitment (not from an offer tx) must not trigger a reveal
const round = await start();
const pk = (a) => SSigmaProp(SGroupElement(ErgoAddress.fromBase58(a).getPublicKeys()[0])).toHex();
// a box of its own: the player's other boxes may all be inputs of the open offer
const spare = toBox(node.fund(playerKey.address.ergoTree, 200_000_000));
const crafted = new TransactionBuilder(await ergo.height()).from([spare])
  .to(new OutputBuilder(2n * BigInt(BET), gameAddress).setAdditionalRegisters({ R4: SColl(SByte, "48454144").toHex(), R5: SColl(SByte, round.answerHash).toHex(), R6: pk(house.address), R7: pk(ergo.address) }))
  .sendChangeTo(ergo.address).payFee(FEE).build().toEIP12Object();
assert.ok((await submit(ergo.signAll(crafted))).ok);
node.mine();
assert.equal((await reveal()).pending, true, "crafted box must not trigger a reveal");
// junk at the public contract address costs the server nothing: game boxes are looked up by id
const junk = new TransactionBuilder(await ergo.height()).from([toBox(node.fund(playerKey.address.ergoTree, 500_000_000))])
  .to(Array.from({ length: 25 }, () => new OutputBuilder(1_000_000n, gameAddress))).sendChangeTo(ergo.address).payFee(FEE).build().toEIP12Object();
assert.ok((await submit(ergo.signAll(junk))).ok);
node.mine();
assert.ok((await unspent(gameAddress)).length >= 25, "junk boxes sit at the contract address");
console.log("crafted game box ignored ok");

// other bet: no cancel transaction (the house would pay a fee per call); the new offer spends the same house box,
// the old one stays valid and known, so whichever the player submits is settled and the other can never confirm
const houseIn = (o) => o.offers.HEAD.unsigned.inputs.filter((_, n) => !o.offers.HEAD.playerIndexes.includes(n)).map((i) => i.boxId);
let pool0 = node.mempool.length;
const fresh = await start("0.02");
assert.equal(fresh.status, 200, JSON.stringify(fresh));
assert.notEqual(fresh.answerHash, round.answerHash);
assert.equal(node.mempool.length, pool0, "bet change sends no transaction: the house pays nothing");
assert.deepEqual(houseIn(fresh), houseIn(round), "the new offer reuses the open offer's house box");
assert.equal((await start("0.02")).answerHash, fresh.answerHash, "same bet: current offer reused");
await play(round, "TAIL"); // the player submits the OLD offer
assert.equal((await submit(complete(fresh.offers.HEAD))).ok, false, "the new offer can no longer confirm");
node.mine();
let last = await reveal();
assert.equal(last.status, 200, JSON.stringify(last));
assert.equal(last.answerHash, round.answerHash, "the old offer the player submitted is the one settled");
assert.equal(Number(last.bet), BET);
// several bet changes, then the newest offer is played
node.mine();
const o1 = await start("0.01"), o2 = await start("0.02"), o3 = await start("0.03");
assert.equal(new Set([o1, o2, o3].map((o) => houseIn(o).join())).size, 1, "all offers of the session share the house box");
pool0 = node.mempool.length;
await play(o3, "HEAD");
assert.equal(node.mempool.length, pool0 + 1);
for (const o of [o1, o2]) assert.equal((await submit(complete(o.offers.TAIL))).ok, false, "older offers are dead once one confirms");
node.mine();
last = await reveal();
assert.equal(last.answerHash, o3.answerHash);
assert.equal((await reveal()).status, 409, "slot cleared after the reveal");

console.log("bet change without cancel tx ok");

// ---- php spark ergoflip:split: equal boxes in one tx, the box of an open offer left alone
node.mine();
for (let i = 0; i < 4; i++) node.fund(ErgoAddress.fromBase58(house.address).ergoTree, 1_200_000_000); // funds to split
const open = await start("0.03");
const reservedIds = open.offers.HEAD.unsigned.inputs.filter((_, n) => !open.offers.HEAD.playerIndexes.includes(n)).map((i) => i.boxId);
const before = node.mempool.length;
let sp = await spark("ergoflip:split", "--size", "1.05", "--max-boxes", "3", "--dry-run");
assert.match(sp.out, /Would split into 3 boxes of 1\.05 ERG/, sp.out);
assert.equal(node.mempool.length, before, "dry run sends nothing");
sp = await spark("ergoflip:split", "--size", "1.05", "--max-boxes", "3");
assert.equal(sp.code, 0, sp.out);
assert.match(sp.out, /Split into 3 boxes of 1\.05 ERG.*1 boxes kept for open offers/s, sp.out);
assert.equal(node.mempool.length, before + 1, "one transaction");
node.mine();
const houseBoxes = await unspent(house.address);
assert.equal(houseBoxes.filter((b) => Number(b.value) === 1_050_000_000).length, 3, "three equal boxes");
assert.ok(reservedIds.every((id) => houseBoxes.some((b) => b.boxId === id)), "open offer's house box untouched");
assert.match((await spark("ergoflip:split", "--if-below", "3")).out, /nothing to do/);
assert.match((await spark("ergoflip:split", "--size", "0.5")).out, /must cover the max bet/);
await play(open, "HEAD"); // the open offer still works after the split
node.mine();
assert.equal((await reveal()).status, 200);
console.log("ergoflip:split ok");

// ---- php spark ergoflip:send: from the free house boxes, biggest first, asks first (--yes skips it)
{
  const before = await unspent(house.address);
  const biggest = before.filter((b) => !reservedIds.includes(b.boxId)).sort((a, b) => Number(b.value) - Number(a.value))[0];
  let r = await spark("ergoflip:send", ergo.address, "0.2", "--dry-run");
  assert.equal(r.code, 0, r.out);
  assert.match(r.out, new RegExp(`Send 0.2 ERG to ${ergo.address}, from box ${biggest.boxId.slice(0, 12)}`));
  assert.match(r.out, /\(dry run, not sent\)/);
  assert.equal((await unspent(house.address)).length, before.length, "dry run sends nothing");
  // more than the biggest free box: the next free boxes join in, never an open offer's
  const free = before.filter((b) => !reservedIds.includes(b.boxId)).map((b) => BigInt(b.value)).sort((a, b) => (b > a ? 1 : -1));
  assert.ok(free.length > 1, "the test needs two free house boxes");
  const more = free[0] + free[1] / 2n; // nanoERG: needs the second box, leaves a valid change
  r = await spark("ergoflip:send", ergo.address, `${more / 1_000_000_000n}.${String(more % 1_000_000_000n).padStart(9, "0")}`, "--dry-run");
  assert.equal(r.code, 0, r.out);
  assert.match(r.out, /from 2 boxes/, r.out);
  for (const [args, msg] of [[[ergo.address], /an amount in ERG or --keep/], [[ergo.address, "1", "--keep", "5"], /not both/], [["9xyz", "1"], /not a mainnet address/],
    [[house.address, "1"], /house address itself/], [[ergo.address, "100000"], /cannot pay/]]) {
    r = await spark("ergoflip:send", ...args, "--yes");
    assert.notEqual(r.code, 0, args.join(" "));
    assert.match(r.out, msg, args.join(" "));
  }
  r = await spark("ergoflip:send", ergo.address, "0.2", "--yes");
  assert.equal(r.code, 0, r.out);
  const txId = /tx: ([0-9a-f]{64})/.exec(r.out)[1];
  const tx = await nodeApi(`/transactions/unconfirmed/byTransactionId/${txId}`);
  assert.deepEqual(tx.inputs.map((i) => i.boxId), [biggest.boxId], "one input: the biggest free box");
  assert.ok(reservedIds.every((id) => !tx.inputs.some((i) => i.boxId === id)), "open offers' boxes untouched");
  // --keep: everything but that much of the whole house wallet (dry run: the summary says what stays)
  const keep = (await unspent(house.address)).reduce((s, b) => s + BigInt(b.value), 0n) - 300_000_000n; // all but 0.3 ERG, in nanoERG
  r = await spark("ergoflip:send", ergo.address, "--keep", `${keep / 1_000_000_000n}.${String(keep % 1_000_000_000n).padStart(9, "0")}`, "--dry-run");
  assert.match(r.out, /Send 0\.2989 ERG/, r.out);
  node.mine();
  console.log("ergoflip:send ok");
}

// ---- php spark ergoflip:settle: the player submits and closes the page; cron settles, the page later shows the result
await spark("ergoflip:settle"); // house wins revealed earlier wait for the cron (reveal never withdraws): take them first
node.mine();
await spark("ergoflip:settle"); // and mark them settled
node.mine();
// open offers (house box still unspent) are skipped without a node call, however many there are
for (const bet of ["0.01", "0.02", "0.03"]) await start(bet);
assert.match((await spark("ergoflip:settle")).out, /\(([3-9]|\d{2,}) open offers skipped\)/, "unplayed offers skipped");
for (const o of [o1, o2]) { // offers of a bet change that can never confirm now: retired, the cron stops checking them
  assert.equal(JSON.parse(readFileSync(`${roundsDir}/${o.answerHash}.json`, "utf8")).outcome, "expired", "dead offer marked expired");
}
const seen = { house: 0, player: 0 };
for (let i = 0; i < 3; i++) {
  const g = await start("0.02");
  await play(g, i % 2 ? "HEAD" : "TAIL");
  assert.match((await spark("ergoflip:settle")).out, /Settled 0 house wins, 0 player wins/, "not in a block yet: nothing done");
  node.mine();
  const pool = node.mempool.length;
  const st1 = await spark("ergoflip:settle");
  assert.equal(st1.code, 0, st1.out);
  const saved = JSON.parse(readFileSync(`${roundsDir}/${g.answerHash}.json`, "utf8"));
  if (saved.outcome === "house") {
    assert.match(st1.out, /house won, took box/);
    assert.equal(node.mempool.length, pool + 1, "one withdraw tx");
    assert.equal(saved.houseTxs.length, 1);
    await spark("ergoflip:settle");
    assert.equal(node.mempool.length, pool + 1, "a second run sends nothing");
    const back = await reveal(); // the player comes back
    assert.equal(back.status, 200, JSON.stringify(back));
    assert.equal(back.won, false);
    assert.deepEqual(back.houseTxs, saved.houseTxs, "the page shows the cron's withdraw");
    assert.equal(node.mempool.length, pool + 1, "reveal does not withdraw again");
    seen.house++;
  } else {
    assert.equal(saved.outcome, "player");
    assert.match(st1.out, /player won, box .* waits for the claim/);
    assert.equal(node.mempool.length, pool, "nothing sent for a player win");
    const back = await reveal();
    assert.equal(back.won, true);
    const claim = await submit(ergo.signAll(buildClaim({ height: await ergo.height(), gameBox: back.claims[0], to: ergo.address, side: back.coin, secret: back.secret })));
    assert.ok(claim.ok);
    node.mine();
    assert.match((await spark("ergoflip:settle")).out, /player claimed in tx/, "the cron records the claim");
    assert.ok(JSON.parse(readFileSync(`${roundsDir}/${g.answerHash}.json`, "utf8")).claimTx, "claimTx saved for the stats page");
    seen.player++;
  }
  node.mine();
}
console.log(`ergoflip:settle ok (${seen.house} house wins taken by cron, ${seen.player} player wins left for the claim)`);
// ---- a house withdraw that drops out of the mempool (node restart) is re-sent by the cron
node.mine();
let dropped = null;
for (let i = 0; i < 10 && !dropped; i++) { // play until the house wins one
  const g = await start("0.02");
  await play(g, "TAIL");
  node.mine();
  await spark("ergoflip:settle");
  const saved = JSON.parse(readFileSync(`${roundsDir}/${g.answerHash}.json`, "utf8"));
  if (saved.outcome === "house") dropped = saved;
  else { const back = await reveal(); await submit(ergo.signAll(buildClaim({ height: await ergo.height(), gameBox: back.claims[0], to: ergo.address, side: back.coin, secret: back.secret }))); node.mine(); }
}
assert.ok(dropped, "the house won one of ten games");
assert.equal(node.mempool.length, 1, "the withdraw is pending");
node.mempool.splice(0); // the node restarts: its mempool is gone
let sp2 = await spark("ergoflip:settle");
assert.match(sp2.out, /dropped from the mempool, re-sent as [0-9a-f]{64}/, sp2.out);
const resentId = sp2.out.match(/re-sent as ([0-9a-f]{64})/)[1];
assert.equal(node.mempool.length, 1, "one new withdraw");
assert.ok(node.mempool[0].inputs.some((x) => x.boxId === dropped.gameBox), "it spends the game box");
await spark("ergoflip:settle");
assert.equal(node.mempool.length, 1, "pending: not re-sent again");
node.mine();
await spark("ergoflip:settle");
const after = JSON.parse(readFileSync(`${roundsDir}/${dropped.answerHash}.json`, "utf8"));
// the re-sent tx may even be byte-identical to the dropped one (same inputs, outputs and height): ids are deduplicated
assert.ok(after.houseTxs.includes(resentId) && after.houseTxs.includes(dropped.houseTxs[0]), "both withdraw ids recorded");
assert.equal(new Set(after.houseTxs).size, after.houseTxs.length, "no duplicate ids");
assert.ok(after.settledAt, "settled once the withdraw is in a block");
assert.equal((await unspent(ErgoAddress.fromErgoTree(st.contract.ergoTree).encode())).some((b) => b.boxId === dropped.gameBox), false, "the game box is spent");
await reveal(); // clear the session's slot for the next checks
console.log("dropped withdraw re-sent ok");

// ---- the player's reveal and the settle cron at the same moment on one house win: only the cron withdraws, once,
// and the reveal's save does not erase it
node.mine();
let raced = null;
for (let i = 0; i < 10 && !raced; i++) {
  const g = await start("0.02");
  await play(g, "HEAD");
  node.mine();
  const [rv, cron] = await Promise.all([reveal(), spark("ergoflip:settle")]);
  const saved = JSON.parse(readFileSync(`${roundsDir}/${g.answerHash}.json`, "utf8"));
  if (saved.outcome === "house") raced = { rv, cron, saved };
  else { await submit(ergo.signAll(buildClaim({ height: await ergo.height(), gameBox: rv.claims[0], to: ergo.address, side: rv.coin, secret: rv.secret }))); node.mine(); }
}
assert.ok(raced, "the house won one of ten games");
assert.equal(raced.rv.status, 200, JSON.stringify(raced.rv));
assert.equal(node.mempool.length, 1, "exactly one withdraw sent");
assert.equal(raced.saved.houseTxs.length, 1, "recorded once, not erased by the reveal's save");
assert.ok(raced.rv.houseTxs.every((t) => raced.saved.houseTxs.includes(t)), "the page shows no withdraw or the cron's one");
assert.doesNotMatch(raced.cron.out, /withdraw failed/, "the second one did not record a failure");
node.mine();
await spark("ergoflip:settle");
assert.ok(JSON.parse(readFileSync(`${roundsDir}/${raced.saved.answerHash}.json`, "utf8")).settledAt, "settled");
console.log("reveal and cron race ok");

// ---- results without the session: by commitment (expired session, lost response, other device), claims by address
async function freshClient(baseUrl = base) {
  const jar2 = new Map();
  let tok = "";
  const c = async (path, body) => {
    const r = await fetch(baseUrl + path, {
      method: body ? "POST" : "GET",
      headers: { cookie: [...jar2].map(([k, v]) => `${k}=${v}`).join("; "), "Content-Type": "application/json", "X-CSRF-TOKEN": tok, "X-Requested-With": "XMLHttpRequest" },
      body: body && JSON.stringify(body),
    });
    for (const ck of r.headers.getSetCookie()) { const [kv] = ck.split(";"); const i = kv.indexOf("="); jar2.set(kv.slice(0, i), kv.slice(i + 1)); }
    const text = await r.text();
    try { return { status: r.status, ...JSON.parse(text) }; } catch { return { status: r.status, html: text }; }
  };
  tok = JSON.parse((await c("/")).html.match(/const CSRF = ("[^"]*")/)[1]);
  return c;
}
node.mine();
const lost = await start("0.02");
const other = await freshClient(); // another browser/device: no session for this game
let rr = await other("/api/reveal", { answerHash: lost.answerHash });
assert.deepEqual([rr.pending, rr.open, rr.secret], [true, true, undefined], "not played: no secret");
await play(lost, "TAIL");
rr = await other("/api/reveal", { answerHash: lost.answerHash });
assert.equal(rr.pending, true);
assert.equal(rr.secret, undefined, "game tx not in a block yet: no secret");
// the claims list says nothing about a game still in the mempool, win or loss (no early result to act on)
assert.equal((await other(`/api/claims?address=${encodeURIComponent(ergo.address)}`)).claims.filter((c) => c.answerHash === lost.answerHash).length, 0, "not listed before its block");
node.mine();
assert.equal((await other("/api/reveal", {})).status, 409, "that session has no game of its own");
assert.equal((await other("/api/reveal", { answerHash: "zz" })).status, 400);
assert.equal((await other("/api/reveal", { answerHash: "0".repeat(64) })).status, 400);
rr = await other("/api/reveal", { answerHash: lost.answerHash });
assert.equal(rr.status, 200, JSON.stringify(rr));
assert.equal(rr.answerHash, lost.answerHash);
const listed = async () => (await other(`/api/claims?address=${encodeURIComponent(ergo.address)}`)).claims.filter((c) => c.answerHash === lost.answerHash);
if (rr.won) {
  const [c] = await listed();
  assert.ok(c && c.secret === rr.secret && c.claims.length === 1, "the win is listed for the player's address, with its secret");
  assert.ok((await submit(ergo.signAll(buildClaim({ height: await ergo.height(), gameBox: c.claims[0], to: ergo.address, side: c.coin, secret: c.secret })))).ok);
  node.mine();
  assert.equal((await listed()).length, 0, "claimed: no longer listed");
  const again = await other("/api/reveal", { answerHash: lost.answerHash });
  assert.deepEqual([again.won, again.claimed, again.claims.length], [true, true, 0], "claimed game: result, nothing left to claim");
} else {
  await spark("ergoflip:settle");
  assert.equal(JSON.parse(readFileSync(`${roundsDir}/${lost.answerHash}.json`, "utf8")).houseTxs.length, 1, "the cron took it");
  assert.equal((await listed()).length, 0, "house wins are never listed");
}
assert.equal((await reveal()).status, 200, "the original session gets the same result afterwards");
assert.equal((await other(`/api/claims?address=nope`)).status, 400);
console.log(`results without the session ok (${rr.won ? "player won, claimed via the address list" : "house won"})`);

// ---- rounds settled behind the server's back are recorded from the chain, never guessed
{
  const readRound = (h) => JSON.parse(readFileSync(`${roundsDir}/${h}.json`, "utf8"));
  const hex = (x) => Buffer.from(x).toString("hex");
  const seen = { house: false, player: false };
  for (let i = 0; i < 20 && !(seen.house && seen.player); i++) {
    const c = await freshClient(); // no session game in the way, and no reveal ever runs for these
    const g = await c("/api/start", { bet: "0.02", address: ergo.address });
    const choice = i % 2 ? "HEAD" : "TAIL";
    await play(g, choice);
    node.mine();
    const r = readRound(g.answerHash);
    const box = (await unspent(gameAddress)).find((b) => b.boxId === r.gameBoxIds[choice]);
    if (choice !== r.side && !seen.house) {
      // the cron was killed between its withdraw and its save: the withdraw is on chain, the round knows nothing
      const w = await houseCli("send", "--box", box.boxId, "--to", house.address, "--amount", String(Number(box.value) - fee), "--reg", `R4=hex:${SIDE[r.side]}`, "--reg", `R5=bytes:${hex(r.secret)}`);
      assert.ok(w.txId, JSON.stringify(w));
      node.mine();
      await spark("ergoflip:settle");
      const after = readRound(g.answerHash);
      assert.equal(after.outcome, "house", "a house win, not guessed as a player claim");
      assert.ok(after.houseTxs.includes(w.txId) && after.settledAt, "the withdraw found on chain is recorded");
      assert.deepEqual([after.choice, after.gameTx], [choice, r.txIds[choice]]);
      seen.house = true;
    } else if (choice === r.side && !seen.player) {
      // the player claims through the claims list before any reveal
      assert.ok((await submit(ergo.signAll(buildClaim({ height: await ergo.height(), gameBox: box, to: ergo.address, side: r.side, secret: r.secret })))).ok);
      node.mine();
      await spark("ergoflip:settle");
      const after = readRound(g.answerHash);
      assert.equal(after.outcome, "player");
      assert.ok(after.claimTx && after.choice === choice && after.gameTx === r.txIds[choice], "claim tx, pick and game tx recorded");
      const rv = await c("/api/reveal", { answerHash: g.answerHash });
      assert.equal(rv.status, 200, `reveal of a retired round must not fail: ${JSON.stringify(rv)}`);
      assert.deepEqual([rv.won, rv.claimed], [true, true]);
      seen.player = true;
    } else {
      await c("/api/reveal", {}); await spark("ergoflip:settle"); // a case already covered: settle it the usual way
      if (choice === r.side) await submit(ergo.signAll(buildClaim({ height: await ergo.height(), gameBox: box, to: ergo.address, side: r.side, secret: r.secret })));
    }
    node.mine();
  }
  assert.ok(seen.house && seen.player, `both cases met: ${JSON.stringify(seen)}`);
  console.log("rounds settled behind the server's back recorded from the chain ok");
}

// ---- round files are replaced atomically (temp file + rename): none half written, no temp file left behind
assert.deepEqual(readdirSync(roundsDir).filter((f) => f.includes(".tmp.")), [], "no temp files left");
for (const f of readdirSync(roundsDir).filter((f) => f.endsWith(".json") && !f.startsWith("."))) {
  assert.ok(JSON.parse(readFileSync(`${roundsDir}/${f}`, "utf8")).answerHash, `${f} is a complete round`);
  assert.equal(statSync(`${roundsDir}/${f}`).mode & 0o777, 0o600, `${f} is owner-only`);
  { const r = JSON.parse(readFileSync(`${roundsDir}/${f}`, "utf8")); if (r.settledAt) assert.ok(r.savedAt >= r.settledAt, `${f}: savedAt is the last write`); }
  assert.ok(statSync(`${roundsDir}/${f}`).size < 4000 && !("offers" in JSON.parse(readFileSync(`${roundsDir}/${f}`, "utf8"))), `${f} stays small: no offer txs, even after reveal and settle`);
}

// ---- one round the node chokes on does not stop the others from settling
{
  const c = await freshClient();
  const g = await c("/api/start", { bet: "0.02", address: ergo.address });
  const r0 = JSON.parse(readFileSync(`${roundsDir}/${g.answerHash}.json`, "utf8"));
  const choice = r0.side === "HEAD" ? "TAIL" : "HEAD"; // a house win for the cron to take
  await play(g, choice);
  node.mine();
  const bad = "0".repeat(63) + "1";
  writeFileSync(`${roundsDir}/${bad}.json`, JSON.stringify({ answerHash: bad, txIds: { HEAD: "aa".repeat(32) }, secret: "00", side: "HEAD", houseInputIds: ["ff".repeat(32)], gameBoxIds: { HEAD: "not a box id" } }), { mode: 0o600 });
  const run = await spark("ergoflip:settle");
  assert.match(run.out, new RegExp(`${bad}: settle skipped this run`), run.out);
  assert.match(run.out, new RegExp(`${g.answerHash}: house won, took box`), "the good round still settled");
  assert.notEqual(run.code, 0, "exit code tells cron something failed");
  rmSync(`${roundsDir}/${bad}.json`); rmSync(`${roundsDir}/${bad}.json.lock`, { force: true });
  node.mine(); await spark("ergoflip:settle");
  console.log("a failing round does not block the others ok");
}

// ---- stats page: settled games counted, no secret leaked
{
  rmSync(`${app}/writable/cache/ergoflip_stats`, { force: true });
  const html = (await call("/stats")).html;
  assert.match(html, /STATS/);
  const played = Number(html.match(/Games played<\/div>\s*<div[^>]*>([\d,]+)</)[1].replace(/,/g, ""));
  assert.ok(played >= 10, `stats count the settled games (${played})`);
  const secrets = (existsSync(roundsDir) ? readdirSync(roundsDir) : []).filter((f) => f.endsWith(".json"))
    .map((f) => JSON.parse(readFileSync(`${roundsDir}/${f}`, "utf8")).secret).filter(Boolean);
  assert.ok(secrets.every((x) => !html.includes(x)), "no round secret on the stats page");
  console.log(`stats page ok (${played} games)`);
}

// ---- operator mails: settled games in digests, each once; low house funds alert, not repeated within 6 h
{
  const mails = existsSync(outbox) ? readFileSync(outbox, "utf8").split("\n---\n").filter((m) => m.trim()) : [];
  const digests = mails.filter((m) => /Subject: ErgoFlip: \d+ games? settled/.test(m));
  assert.ok(digests.length >= 1, `settled games were mailed (${mails.length} mails)`);
  assert.ok(mails.every((m) => m.startsWith("To: operator@example.invalid")));
  const games = digests.flatMap((m) => [...m.matchAll(/game https:\/\/ergexplorer\.com\/transactions\/([0-9a-f]{64})/g)].map((x) => x[1]));
  assert.ok(games.length >= 1 && new Set(games).size === games.length, "each game mailed exactly once");
  assert.match(digests.join(), /(PLAYER WON|HOUSE WON) +0\.0\d+ ERG +pick (HEAD|TAIL) \/ coin (HEAD|TAIL)/);
  const low = await sparkWith({ GAME_MAX_BET: "1000000000000" }, "ergoflip:settle"); // no box covers 1000 ERG
  assert.match(low.out, /Mailed the low funds alert/, low.out);
  assert.match(readFileSync(outbox, "utf8"), /Subject: ErgoFlip: house funds low[\s\S]*Fund the house: 9/);
  assert.doesNotMatch((await sparkWith({ GAME_MAX_BET: "1000000000000" }, "ergoflip:settle")).out, /low funds alert/, "not repeated within 6 hours");
  // boxes too small for a max bet alone but enough together: bets still go through (combined), so no mail, a hint only
  const free = (await unspent(house.address)).filter((b) => !b.assets?.length).map((b) => BigInt(b.value)).sort((x, y) => (y > x ? 1 : -1));
  assert.ok(free.length >= 2, "test needs 2 house boxes");
  const between = String(free[0] + 1_000_000n); // more than the biggest box, well under the total
  const mailsBefore = readFileSync(outbox, "utf8").length;
  const split = await sparkWith({ GAME_MAX_BET: between }, "ergoflip:settle");
  assert.match(split.out, /No single house box covers a max bet/, split.out);
  assert.equal(readFileSync(outbox, "utf8").length, mailsBefore, "no low funds mail while boxes together cover it");
  console.log(`operator mails ok (${digests.length} digests, ${games.length} games, low funds alert)`);
}

// ---- per-IP rate limit: a second server with start limited to 3 per minute
const { url: base2 } = await startPhp({ THROTTLE_START_PER_MIN: "3", THROTTLE_API_PER_MIN: "0" }, "server 2");
const page2 = await fetch(base2);
const cookie2 = page2.headers.getSetCookie().map((c) => c.split(";")[0]).join("; ");
const csrf2 = JSON.parse((await page2.text()).match(/const CSRF = ("[^"]*")/)[1]);
const start2 = () => fetch(`${base2}/api/start`, { method: "POST", headers: { cookie: cookie2, "Content-Type": "application/json", "X-CSRF-TOKEN": csrf2 }, body: JSON.stringify({ bet: "0.001", address: ergo.address }) });
// fresh bucket: the throttler keeps its count in writable/cache across runs (key: bucket + md5 of the client IP)
const bucket = `${app}/writable/cache/throttler_ergoflip-start-${createHash("md5").update("127.0.0.1").digest("hex")}`;
for (const f of [bucket, `${bucket}Time`]) rmSync(f, { force: true });
const codes = [];
for (let i = 0; i < 4; i++) codes.push((await start2()).status);
assert.deepEqual(codes.slice(0, 3), [400, 400, 400], "under the limit: requests reach the app (bet too small -> 400)");
const limited = await start2();
assert.equal(codes[3], 429, `4th start in a minute is rate limited, got ${codes}`);
assert.equal(limited.status, 429);
assert.ok(Number(limited.headers.get("retry-after")) >= 1, "Retry-After header");
assert.match((await limited.json()).error, /Too many requests/);
assert.equal((await fetch(`${base2}/api/state`, { headers: { cookie: cookie2 } })).status, 200, "other API calls have their own bucket");
console.log("rate limit ok");

// ---- the game tx takes only the player boxes it needs: no big box, no tokens dragged along
{
  // a wallet of its own per case (real boxes on the fake node: Fleet checks box ids), offered through /api/start
  const offerWith = async (make) => {
    const owner = newWallet(), tree = ErgoAddress.fromBase58(owner.address).ergoTree;
    const pbox = (erg, tokens = 0) => node.fund(tree, String(Math.round(erg * 1e9)), Array.from({ length: tokens }, (_, i) => ({ tokenId: (i + 1).toString(16).padStart(64, "c"), amount: "5" })));
    const boxes = make(pbox);
    const r = await (await freshClient())("/api/start", { bet: "0.01", address: owner.address });
    return { r, boxes, tree, ids: r.offers ? r.offers.HEAD.unsigned.inputs.filter((i) => i.ergoTree === tree).map((i) => i.boxId).sort() : assert.fail(JSON.stringify(r)) };
  };
  const big = (pbox) => pbox(1289, 2);
  let o = await offerWith((b) => [b(0.0078), big(b), b(0.05), b(0.02)]);
  assert.deepEqual(o.ids, [o.boxes[3].boxId], "the smallest token-free box that covers bet + fee alone");
  o = await offerWith((b) => [big(b), b(0.0078), b(0.005), b(0.0045)]);
  assert.deepEqual(o.ids, [o.boxes[1].boxId, o.boxes[2].boxId].sort(), "token-free boxes combined, biggest first, before the token box");
  o = await offerWith((b) => [big(b), b(0.0078)]);
  assert.deepEqual(o.ids, [o.boxes[0].boxId], "the token box only when nothing else covers it (alone: it is enough)");
  assert.equal(o.r.offers.HEAD.unsigned.outputs.find((x) => x.ergoTree === o.tree).assets.length, 2, "its tokens come back in the change");
  assert.deepEqual(o.r.offers.HEAD.unsigned.inputs.map((i) => i.boxId), o.r.offers.TAIL.unsigned.inputs.map((i) => i.boxId), "both versions spend the same boxes");
  const poor = newWallet();
  node.fund(ErgoAddress.fromBase58(poor.address).ergoTree, "7800000");
  assert.match((await (await freshClient())("/api/start", { bet: "0.01", address: poor.address })).error ?? "", /not enough ERG/);
  console.log("player boxes picked sparingly ok");
}

// ---- a session whose round file is gone (deleted, lost) is dropped instead of blocking new games
{
  const c = await freshClient();
  const g = await c("/api/start", { bet: "0.02", address: ergo.address });
  await play(g, "HEAD"); // on chain: without the fix, start would answer "waiting for the result" until the session expires
  node.mine();
  rmSync(`${roundsDir}/${g.answerHash}.json`);
  assert.equal((await c("/api/reveal", {})).error, "No open game", "the lost round is dropped: a definite answer, the page stops");
  const again = await c("/api/start", { bet: "0.02", address: ergo.address });
  assert.ok(again.answerHash && again.answerHash !== g.answerHash, `a new game starts: ${JSON.stringify(again)}`);
  console.log("lost round file dropped from the session ok");
}
{
  const c = await freshClient();
  const g = await c("/api/start", { bet: "0.02", address: ergo.address });
  assert.equal((await c("/api/cancel", {})).status, 200);
  assert.equal((await c("/api/state")).round, null, "a cancelled offer is gone from the session");
  const again = await c("/api/start", { bet: "0.02", address: ergo.address });
  assert.ok(again.answerHash && again.answerHash !== g.answerHash, "NEW GAME after cancel gets a fresh offer");
  await play(again, "HEAD");
  assert.match((await c("/api/cancel", {})).error ?? "", /already on chain/, "a played game cannot be cancelled");
  node.mine();
  console.log("cancel ok");
}

// ---- a wallet whose ERG sits on another address than its change address (Nautilus spreads funds over many)
{
  const m = newWallet().mnemonic;
  const k0 = ErgoHDKey.fromMnemonicSync(m).deriveChild(0), k1 = ErgoHDKey.fromMnemonicSync(m).deriveChild(1);
  const change = k0.address.encode(), other = k1.address.encode();
  node.fund(k0.address.ergoTree, 5_000_000); // the change address alone cannot pay 0.02 + fee
  node.fund(k1.address.ergoTree, 300_000_000);
  node.mine();
  const c = await freshClient();
  assert.match((await c("/api/start", { bet: "0.02", address: change })).error ?? "", /not enough ERG/, "the change address alone is not enough");
  const c2 = await freshClient();
  const g = await c2("/api/start", { bet: "0.02", address: change, addresses: [change, other] });
  assert.ok(g.offers, JSON.stringify(g));
  const offer = g.offers.HEAD, tx = offer.unsigned;
  const gameTree = (await c2("/api/state")).contract.ergoTree;
  assert.ok(offer.playerIndexes.some((n) => tx.inputs[n].ergoTree === k1.address.ergoTree), "the bet is paid from the other address");
  assert.equal(checkOffer({ offer, choice: "HEAD", playerAddress: change, walletAddresses: [change, other], contractTree: gameTree, answerHash: g.answerHash, price: 20_000_000 }), null, "checkOffer accepts inputs of any wallet address");
  assert.match(checkOffer({ offer, choice: "HEAD", playerAddress: change, contractTree: gameTree, answerHash: g.answerHash, price: 20_000_000 }) ?? "", /not exactly your boxes/, "without the wallet list the other address is not yours");
  assert.equal(tx.outputs.find((o) => o.ergoTree === k1.address.ergoTree), undefined, "change goes to the change address, not the paying one");
  // like Nautilus: each input signed by the wallet key that owns it
  const owners = [k0, k1].filter((k) => offer.playerIndexes.some((n) => tx.inputs[n].ergoTree === k.address.ergoTree));
  const signed = new Prover().signTransaction(tx, owners);
  const res = await submit(completeOffer(offer, offer.playerIndexes.map((n) => signed.inputs[n])));
  assert.ok(res.ok, JSON.stringify(res.body));
  node.mine();
  assert.match((await c2("/api/start", { bet: "0.02", address: change, addresses: Array(21).fill(other) })).error ?? "", /Invalid wallet addresses/, "at most 20 addresses");
  assert.match((await c2("/api/start", { bet: "0.02", address: change, addresses: ["nope"] })).error ?? "", /Invalid wallet address/);
  console.log("multi-address wallet ok");
}

// ---- an internal failure (here: the wallet CLI missing) is logged, never shown: no paths, no stderr
{
  const { proc: php3, url: base3 } = await startPhp({ ERGO_CLI: "/nonexistent-dir/ergo-wallet.mjs" }, "server 3");
  const c3 = await freshClient(base3);
  const r = await c3("/api/start", { bet: "0.05", address: ergo.address });
  assert.equal(r.status, 503, JSON.stringify(r));
  assert.equal(r.error, "Service temporarily unavailable, please try again");
  assert.doesNotMatch(JSON.stringify(r), /nonexistent|\/Users\/|node_modules|stderr|exit \d/, "no internal detail in the answer");
  assert.match((await c3("/api/start", { bet: "0.001", address: ergo.address })).error ?? "", /^Bet must be between/, "player-facing errors still shown");
  php3.kill();
  console.log("internal errors hidden ok");
}
// ---- production forces HTTPS (redirect + HSTS, secure cookies) unless .env overrides it
{
  const prod = await startPhp({ CI_ENVIRONMENT: "production" }, "production server");
  const r = await fetch(`${prod.url}/`, { redirect: "manual" });
  assert.ok([301, 302, 303, 307, 308].includes(r.status), `HTTP is redirected in production (${r.status})`);
  assert.match(r.headers.get("location") ?? "", /^https:\/\//, "to HTTPS");
  assert.match(r.headers.get("strict-transport-security") ?? "", /max-age=\d+/, "with HSTS");
  prod.proc.kill();
  const local = await startPhp({ CI_ENVIRONMENT: "production", "app.forceGlobalSecureRequests": "false", "cookie.secure": "false" }, "local production server");
  const page = await fetch(`${local.url}/`);
  assert.equal(page.status, 200, "an explicit .env override still allows plain HTTP (local production test)");
  local.proc.kill();
  console.log("production HTTPS ok");
}
console.log("all e2e checks passed");
process.exit(0);
