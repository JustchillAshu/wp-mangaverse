/* Window geometry independent of browser APIs. */
(function (scope) {
  'use strict';
  class ReaderWindow {
    constructor(pages) { this.pages = pages; this.offsets = [0]; }
    resize(width) {
      this.offsets = [0];
      for (const page of this.pages) this.offsets.push(this.offsets.at(-1) + width * page.height / page.width);
    }
    pageAt(y) {
      let low = 0, high = this.pages.length;
      while (low < high) {
        const middle = Math.floor((low + high) / 2);
        if (this.offsets[middle + 1] <= y) low = middle + 1;
        else high = middle;
      }
      return Math.max(0, Math.min(this.pages.length - 1, low));
    }
    range(y, viewportHeight = 0) {
      const current = this.pageAt(Math.max(0, y));
      const start = Math.max(0, Math.min(current - 1, this.pages.length - 5));
      // Very short slices may need more than five images to fill the viewport.
      const lastVisible = this.pageAt(Math.max(0, y) + viewportHeight);
      return { current, start, end: Math.min(this.pages.length, Math.max(start + 5, lastVisible + 2)) };
    }
  }
  scope.MangaverseReaderWindow = ReaderWindow;
  scope.MangaverseSpreads = function (pages, doublePage, coverAlone = true) {
    const groups = [];
    for (let index = 0; index < pages.length;) {
      const wide = page => page.width > page.height;
      if (!doublePage || (index === 0 && coverAlone) || wide(pages[index]) || !pages[index + 1] || wide(pages[index + 1])) {
        groups.push([index++]);
      } else { groups.push([index, index + 1]); index += 2; }
    }
    return groups;
  };
})(window);
