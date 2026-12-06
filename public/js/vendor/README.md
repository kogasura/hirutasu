# public/js/vendor

外から取ってきた JS。手で書き換えない。版を上げるときは、ファイルを差し替えてこの表を直す（設計書 §8・§13-3）。

| ファイル | 中身 | 版 | 取ってきた所 | sha256 | ライセンス |
|---|---|---|---|---|---|
| `alpinejs-csp-3.17.5.min.js` | Alpine.js の CSP 版（`@alpinejs/csp` の `dist/cdn.min.js`） | 3.17.5 | https://cdn.jsdelivr.net/npm/@alpinejs/csp@3.17.5/dist/cdn.min.js | `48c170c92032e527cbae71b8ce75cf1f96ca06fa869a6120ef0fe438d8e92c36` | MIT（下） |

- 2026-11-29 に curl で取った。unpkg（https://unpkg.com/@alpinejs/csp@3.17.5/dist/cdn.min.js）と、npm の tarball（https://registry.npmjs.org/@alpinejs/csp/-/csp-3.17.5.tgz・integrity `sha512-7e5lYgzJJL2eZ7esnx+E7wtxws+VDs9em9ztttZ+AQAYEng2bABHFp2SUga0wt84RyfL7hc6B+S/RGglXsPf6w==` が合う）の中の同じファイルとも sha256 が同じ。
- 中に `@vue/reactivity` 3.5.41（MIT）が入っている。そのライセンスの注記はファイルの末尾にある。
- CDN から読まない。npm を使わない。
- 読み込みの順: `public/js/` の部品のファイル（`app.js`・`menu-sort.js`・`order.js`）を先に、このファイルを後に、どれも `defer` で読む（Alpine は読まれた直後に動き出すので、`alpine:init` の登録が先に要る）。

## Alpine.js のライセンス

https://raw.githubusercontent.com/alpinejs/alpine/v3.17.5/LICENSE.md

```
# MIT License

Copyright © 2019-2025 Caleb Porzio and contributors

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
```
