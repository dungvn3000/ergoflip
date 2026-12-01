// Player side of the one-box coin flip, with Fleet SDK; Nautilus signs.
// Bare imports: the page maps them to the self-hosted bundles in public/js/vendor (import map); Node resolves them from node_modules.
import { TransactionBuilder, OutputBuilder, RECOMMENDED_MIN_FEE_VALUE } from "@fleet-sdk/core";
import { SColl, SByte } from "@fleet-sdk/serializer";

export const FEE = RECOMMENDED_MIN_FEE_VALUE; // 1100000, same as Game::FEE on the server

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
    .to(new OutputBuilder(BigInt(box.value) - FEE, to).setAdditionalRegisters({ R4: bytes(utf8hex(side)), R5: bytes(utf8hex(secret)) }))
    .sendChangeTo(to)
    .payFee(FEE)
    .build()
    .toEIP12Object();
}
