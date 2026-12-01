// House side of a one-box coin flip: builds the game tx twice (player picks HEAD or TAIL) and signs ONLY the house inputs.
// Both versions spend the same boxes, so at most one can ever confirm. The player completes one with Nautilus'
// sign_tx_inputs and submits it: the house has signed before knowing the pick, so it cannot back out of a losing game.
//
// stdin:  {height, network, houseBoxes, playerBoxes, gameAddress, price, fee, answerHash, playerAddress, reuseHouseBoxIds?}
// env:    ERGO_MNEMONIC (house), ERGO_PASSPHRASE, ERGO_PHP_DIR (Fleet SDK comes from ergo_php's node_modules)
// stdout: {houseInputIds, offers: {HEAD: {txId, unsigned, signed, playerIndexes}, TAIL: {...}}} or {error}
// shortcut: lives here because the ergo_php CLI has no multi-party signing; move it into the CLI when it gets one.
import { createRequire } from "node:module";
import { resolve } from "node:path";
import { randomInt } from "node:crypto";

const req = createRequire(resolve(process.env.ERGO_PHP_DIR ?? `${import.meta.dirname}/../../ergo_php`, "package.json"));
const { ErgoHDKey, Prover } = await import(req.resolve("@fleet-sdk/wallet"));
const { TransactionBuilder, OutputBuilder, ErgoAddress, Network, SAFE_MIN_BOX_VALUE } = await import(req.resolve("@fleet-sdk/core"));
const { SColl, SByte, SSigmaProp, SGroupElement } = await import(req.resolve("@fleet-sdk/serializer"));

const fail = (m) => { throw new Error(m); };
const json = (o) => JSON.stringify(o, (_, v) => (typeof v === "bigint" ? String(v) : v));
const SIDE = { HEAD: "0201", TAIL: "0200" }; // serialized Byte register of each side (House::SIDES)
const box = (b) => ({ ...b, value: String(b.value), assets: (b.assets ?? []).map((t) => ({ tokenId: t.tokenId, amount: String(t.amount) })), additionalRegisters: Array.isArray(b.additionalRegisters) ? {} : b.additionalRegisters ?? {} });

try {
  const p = JSON.parse(await new Response(process.stdin).text());
  const key = ErgoHDKey.fromMnemonicSync(process.env.ERGO_MNEMONIC.trim(), { passphrase: process.env.ERGO_PASSPHRASE ?? "" }).deriveChild(0); // = CLI --index 0
  const network = p.network === "testnet" ? Network.Testnet : Network.Mainnet;
  const houseAddress = key.address.encode(network);
  const houseTree = key.address.ergoTree;
  const price = BigInt(p.price), fee = BigInt(p.fee);

  // house stake, token-free (no house token may end up in the player's change); change must be zero or a valid box.
  // One box picked at random among those that cover the bet alone: concurrent players then rarely pick the same box
  // (offers sharing a box are exclusive: the first one submitted wins). With a split house wallet this spreads games out.
  const fits = (v) => v >= price && (v === price || v - price >= SAFE_MIN_BOX_VALUE);
  const free = p.houseBoxes.filter((b) => !b.assets?.length);
  const single = free.filter((b) => fits(BigInt(b.value)));
  const picked = [];
  let sum = 0n;
  if (p.reuseHouseBoxIds?.length) {
    // bet change: exactly the house boxes of the open offer, so the old and new offers exclude each other on chain
    for (const id of p.reuseHouseBoxIds) {
      const b = free.find((x) => x.boxId === id) ?? fail("your open offer's house box is gone, start a new game");
      picked.push(box(b));
      sum += BigInt(b.value);
    }
    if (!fits(sum)) throw new Error("your open offer's house box cannot cover this bet: play it or wait for it to expire");
  } else if (single.length) {
    const b = single[randomInt(single.length)];
    picked.push(box(b));
    sum = BigInt(b.value);
  } else {
    // no single box is enough: biggest boxes first until they cover it
    for (const b of free.sort((a, b) => (BigInt(b.value) > BigInt(a.value) ? 1 : -1))) {
      if (fits(sum)) break;
      picked.push(box(b));
      sum += BigInt(b.value);
    }
  }
  if (!fits(sum)) throw new Error("the house cannot cover this bet right now");

  // player stake + fee: only the boxes needed, so a game tx neither drags the wallet's big box or tokens along (shown to
  // anyone on the explorer, and locked while the tx is pending). Smallest token-free box that covers it alone; else
  // token-free boxes, biggest first; tokens only when nothing else covers it (they then come back in the change).
  // Change must be zero or a valid box, and a valid box whenever tokens ride along.
  function pickPlayer(boxes, need) {
    const val = (b) => BigInt(b.value);
    const ok = (sum, tokens) => sum >= need && ((!tokens && sum === need) || sum - need >= SAFE_MIN_BOX_VALUE);
    const plain = boxes.filter((b) => !b.assets?.length);
    const single = plain.filter((b) => ok(val(b), false)).sort((a, b) => (val(a) < val(b) ? -1 : val(a) > val(b) ? 1 : 0));
    if (single.length) return [single[0]];
    for (const pool of [plain, boxes]) {
      const out = []; let sum = 0n, tokens = false;
      for (const b of [...pool].sort((a, b) => (val(b) > val(a) ? 1 : val(b) < val(a) ? -1 : 0))) {
        out.push(b); sum += val(b); tokens ||= !!b.assets?.length;
        if (ok(sum, tokens)) return out;
      }
    }
    throw new Error("not enough ERG in your wallet for this bet + fee");
  }
  const playerPk = ErgoAddress.fromBase58(p.playerAddress).getPublicKeys()[0];
  if (!playerPk) throw new Error("player address must be a regular wallet address (P2PK)");
  const regs = (choice) => ({
    R4: SIDE[choice], // player's pick
    R5: SColl(SByte, p.answerHash).toHex(), // house commitment blake2b256(secret ++ side)
    R6: SSigmaProp(SGroupElement(key.publicKey)).toHex(),
    R7: SSigmaProp(SGroupElement(playerPk)).toHex(),
  });
  const build = (choice, inputs, all) => {
    const outs = [new OutputBuilder(2n * price, p.gameAddress).setAdditionalRegisters(regs(choice))]; // OUTPUTS(0) = the one game box
    if (sum > price) outs.push(new OutputBuilder(sum - price, houseAddress)); // house change, exact
    return new TransactionBuilder(p.height)
      .from(inputs, { ensureInclusion: all })
      .configureSelector((s) => s.ensureInclusion(picked.map((b) => b.boxId)))
      .to(outs)
      .sendChangeTo(p.playerAddress) // player pays the fee; the rest of the player's inputs come back to them
      .payFee(fee)
      .build()
      .toEIP12Object();
  };

  const head = build("HEAD", [...picked, ...pickPlayer(p.playerBoxes, price + fee).map(box)], true);
  const tail = build("TAIL", head.inputs.map((i) => box(i)), true); // same inputs: only one version can confirm
  const offers = {};
  for (const [choice, unsigned] of [["HEAD", head], ["TAIL", tail]]) {
    const ids = unsigned.inputs.map((i) => i.boxId);
    if (ids.join() !== head.inputs.map((i) => i.boxId).join()) throw new Error("HEAD/TAIL inputs differ");
    const playerIndexes = unsigned.inputs.flatMap((i, n) => (i.ergoTree === houseTree ? [] : [n]));
    if (!playerIndexes.length) throw new Error("not enough ERG in your wallet for this bet + fee");
    // Prover signs every input with the house key; only the house inputs' proofs are valid, the player's are blanked
    const signed = new Prover().signTransaction(unsigned, [key]);
    signed.inputs = signed.inputs.map((inp, n) => (playerIndexes.includes(n) ? { ...inp, spendingProof: { proofBytes: "", extension: {} } } : inp));
    // gameBoxId: the game box this version would create (box ids derive from tx id + index): looked up directly later
    offers[choice] = { txId: signed.id, gameBoxId: signed.outputs[0].boxId, unsigned, signed, playerIndexes };
  }
  process.stdout.write(json({ houseInputIds: picked.map((b) => b.boxId), offers }) + "\n");
} catch (e) {
  // the house stake is checked above, so Fleet's InsufficientInputs here means the player's boxes do not cover bet + fee
  const message = /^Insufficient inputs/.test(e.message) ? "not enough ERG in your wallet for this bet + fee" : e.message;
  process.stdout.write(json({ error: message }) + "\n");
  process.exitCode = 1;
}
