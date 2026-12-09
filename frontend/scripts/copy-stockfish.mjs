import { copyFileSync, existsSync, mkdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = dirname(dirname(fileURLToPath(import.meta.url)));
const source = join(root, 'node_modules', 'stockfish', 'bin');
const target = join(root, 'src', 'assets', 'stockfish');
const files = ['stockfish-19-lite-single.js', 'stockfish-19-lite-single.wasm'];

mkdirSync(target, { recursive: true });

for (const file of files) {
  const from = join(source, file);
  if (!existsSync(from)) {
    console.error(`Missing Stockfish asset: ${from}`);
    process.exit(1);
  }
  copyFileSync(from, join(target, file));
}

const license = join(root, 'node_modules', 'stockfish', 'Copying.txt');
if (existsSync(license)) {
  copyFileSync(license, join(target, 'LICENSE-stockfish.txt'));
}

console.log(`Copied Stockfish ${files.length} worker files to src/assets/stockfish`);
