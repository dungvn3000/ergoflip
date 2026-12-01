// Copies the font files app.css uses from @fontsource to public/fonts (committed).
import { copyFileSync, mkdirSync } from "node:fs";
mkdirSync("public/fonts", { recursive: true });
for (const [pkg, file] of [
  ["vt323", "vt323-vietnamese-400-normal"], ["vt323", "vt323-latin-ext-400-normal"], ["vt323", "vt323-latin-400-normal"],
  ["press-start-2p", "press-start-2p-latin-400-normal"],
]) copyFileSync(`node_modules/@fontsource/${pkg}/files/${file}.woff2`, `public/fonts/${file}.woff2`);
