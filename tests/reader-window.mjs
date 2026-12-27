import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
const context = { window: {} }; vm.createContext(context);
vm.runInContext(readFileSync(new URL('../assets/src/reader/reader-window.js', import.meta.url), 'utf8'), context);
const Model = context.window.MangaverseReaderWindow;
const model = new Model(Array.from({length: 500}, () => ({width: 800, height: 1600})));
model.resize(400);
assert.equal(model.pageAt(0), 0); assert.equal(model.pageAt(800), 1);
assert.equal(model.pageAt(1e9), 499); assert.equal(model.pageAt(-100), 0);
for (let y = 0; y < 400000; y += 137) {
  const r = model.range(y, 700);
  assert.ok(r.current >= r.start && r.current < r.end);
  assert.ok(r.end - r.start <= 5);
}
model.resize(800); assert.equal(model.pageAt(800), 0); assert.equal(model.pageAt(1600), 1);
const short = new Model(Array.from({length: 500}, () => ({width: 800, height: 20})));
short.resize(400); const range = short.range(1000, 700);
assert.ok(range.end > short.pageAt(1700)); assert.ok(range.end - range.start < 80);
const single = new Model([{width:800,height:1600}]); single.resize(400);
assert.equal(single.range(0, 700).end, 1);
console.log('Reader geometry checks passed (500 pages, bounds, resize, short slices).');
const spreads = context.window.MangaverseSpreads;
const portraits = Array.from({length:7}, () => ({width:800,height:1200}));
const normalized = value => JSON.parse(JSON.stringify(value));
assert.deepEqual(normalized(spreads(portraits,true)), [[0],[1,2],[3,4],[5,6]]);
assert.deepEqual(normalized(spreads(portraits,true,false)), [[0,1],[2,3],[4,5],[6]]);
assert.deepEqual(normalized(spreads(portraits,false)), [[0],[1],[2],[3],[4],[5],[6]]);
const mixed = portraits.map((page,index) => index === 3 ? {width:1600,height:800} : page);
assert.deepEqual(normalized(spreads(mixed,true)), [[0],[1,2],[3],[4,5],[6]]);
for (let length = 0; length < 52; length++) {
  const pages = Array.from({length}, (_,index) => ({width:index % 5 === 0 ? 1600 : 800,height:1200}));
  for (const cover of [true,false]) {
    const groups = normalized(spreads(pages,true,cover));
    assert.deepEqual(groups.flat(), Array.from({length}, (_,index) => index));
    for (const group of groups) {
      assert.ok(group.length >= 1 && group.length <= 2);
      if (group.some(index => pages[index].width > pages[index].height)) assert.equal(group.length,1);
    }
  }
}
console.log('Spread checks passed (covers, panoramas, odd counts, no missing/duplicate pages).');
