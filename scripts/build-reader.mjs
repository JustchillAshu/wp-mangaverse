import { copyFile, mkdir } from 'node:fs/promises';
const source = new URL('../assets/src/reader/', import.meta.url);
const target = new URL('../assets/build/', import.meta.url);
await mkdir(target, { recursive: true });
for (const name of ['reader.js', 'reader-window.js', 'reader-state.js', 'reader.css']) await copyFile(new URL(name, source), new URL(name, target));
console.log('Reader assets built.');
