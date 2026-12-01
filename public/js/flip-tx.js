// Player side of the one-box coin flip, with Fleet SDK; Nautilus signs.
// Bare imports: the page maps them to the self-hosted bundles in public/js/vendor (import map); Node resolves them from node_modules.
import { TransactionBuilder, OutputBuilder, ErgoAddress, RECOMMENDED_MIN_FEE_VALUE, FEE_CONTRACT } from "@fleet-sdk/core";
import { SColl, SByte, SSigmaProp, SGroupElement } from "@fleet-sdk/serializer";

export const FEE = RECOMMENDED_MIN_FEE_VALUE; // 1100000, same as Game::FEE on the server

export const SIDE = { HEAD: "0201", TAIL: "0200" }; // serialized Byte register of each side (House::SIDES)
const utf8hex = (s) => Array.from(new TextEncoder().encode(s), (b) => b.toString(16).padStart(2, "0")).join("");
// registers as serialized hex: independent of which serializer copy the CDN bundled into core
const bytes = (hex) => SColl(SByte, hex || new Uint8Array()).toHex();

/** node box JSON (from the PHP API) -> Fleet box; PHP encodes an empty register map as [] */
export const toBox = (b) => ({
  boxId: b.boxId,
  transactionId: b.transactionId,
  index: b.index,
  value: String(b.value),
  ergoTree: b.ergoTree,
  creationHeight: b.creationHeight,
  assets: (b.assets ?? []).map((t) => ({ tokenId: t.tokenId, amount: String(t.amount) })),
  // spread: boxes held in Alpine state are Proxies, which Nautilus' postMessage cannot clone (DataCloneError)
  additionalRegisters: Array.isArray(b.additionalRegisters) ? {} : { ...b.additionalRegisters },
});

/**
 * What the player is about to sign, checked against what the page promises. Returns null when fine, else the problem.
 * Guards against a buggy (or tampered) offer builder; the page's own JS comes from the same server, so a determined
 * operator could still serve a page without it: Nautilus' tx preview stays the last word.
 *   offer: one version from /api/start; choice: 'HEAD'|'TAIL' of that version; contractTree: published game contract
 */
export function checkOffer({ offer, choice, playerAddress, walletAddresses = [], contractTree, answerHash, price }) {
  const tx = offer.unsigned, game = tx.outputs[0], regs = game?.additionalRegisters ?? {};
  const me = ErgoAddress.fromBase58(playerAddress);
  // every address of the wallet: Nautilus may hold the ERG for the bet on any of them
  const trees = new Set([playerAddress, ...walletAddresses].map((a) => ErgoAddress.fromBase58(a).ergoTree));
  if (game?.ergoTree !== contractTree) return "the game box is not under the published contract";
  if (BigInt(game.value) !== 2n * BigInt(price)) return "the game box does not hold 2 × the bet";
  if (regs.R4 !== SIDE[choice]) return `the game box does not record your pick (${choice})`;
  if (regs.R5 !== bytes(answerHash)) return "the game box does not hold the commitment you were shown";
  if (regs.R7 !== SSigmaProp(SGroupElement(me.getPublicKeys()[0])).toHex()) return "a win would not be payable to your wallet";

  // you sign exactly your inputs
  const mine = (b) => trees.has(b.ergoTree);
  const yours = tx.inputs.flatMap((b, n) => (mine(b) ? [n] : []));
  if (yours.join() !== [...offer.playerIndexes].sort((a, b) => a - b).join()) return "the inputs to sign are not exactly your boxes";
  // you pay exactly bet + fee, your tokens all come back, the network fee is the usual one
  const erg = (bs) => bs.filter(mine).reduce((t, b) => t + BigInt(b.value), 0n);
  const fee = tx.outputs.filter((b) => b.ergoTree === FEE_CONTRACT).reduce((t, b) => t + BigInt(b.value), 0n);
  if (fee !== BigInt(FEE)) return `unexpected network fee (${fee} nanoERG)`;
  const paid = erg(tx.inputs) - erg(tx.outputs);
  if (paid !== BigInt(price) + BigInt(FEE)) return `you would pay ${paid} nanoERG instead of bet + fee`;
  const tokens = (bs) => bs.filter(mine).flatMap((b) => b.assets ?? []).reduce((m, t) => m.set(t.tokenId, (m.get(t.tokenId) ?? 0n) + BigInt(t.amount)), new Map());
  const tin = tokens(tx.inputs), tout = tokens(tx.outputs);
  if ([...tin].some(([id, n]) => tout.get(id) !== n) || tout.size !== tin.size) return "your tokens would not all come back to you";
  return null;
}

/**
 * The game tx: the house-signed version (offer.signed) with the player's proofs (from ergo.sign_tx_inputs, in
 * offer.playerIndexes order) put into the player's inputs.
 */
export function completeOffer(offer, playerInputs) {
  return {
    ...offer.signed,
    inputs: offer.signed.inputs.map((inp, n) => {
      const k = offer.playerIndexes.indexOf(n);
      if (k < 0) return inp;
      if (playerInputs[k].boxId !== inp.boxId) throw new Error(`signed input ${k} is not box ${inp.boxId}`);
      return { boxId: inp.boxId, spendingProof: playerInputs[k].spendingProof };
    }),
  };
}

/**
 * Winner takes the game box: OUTPUTS(0).R4 = house side, R5 = house secret (revealed by the server once the game
 * box is in a block). The contract reads SELF, so input order does not matter.
 */
export function buildClaim({ height, gameBox, to, side, secret }) {
  const box = toBox(gameBox);
  return new TransactionBuilder(height)
    .from([box])
    .to(new OutputBuilder(BigInt(box.value) - FEE, to).setAdditionalRegisters({ R4: SIDE[side], R5: bytes(utf8hex(secret)) }))
    .sendChangeTo(to)
    .payFee(FEE)
    .build()
    .toEIP12Object();
}
