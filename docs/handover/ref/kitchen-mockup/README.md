# 弁当屋の画面の見本

- `hirutasu-vendor.html` は、claude.ai に公開した見本「昼タス 弁当屋の画面」（https://claude.ai/artifact/MGBnmRSZqGnD9D3S2sRTKw ・2026-11-29 に読んだ版）と同じ中身。公開のときに付く外枠（doctype・head・body）だけが無い。
- `hirutasu-vendor.page.html` は、公開されているページそのもの（外枠つき）。ブラウザでそのまま開いて見るときはこちら。
- 設計書（`../../design.md` §0・§13）では、この見本を「見た目と部品の正」にしている。項目・状態・操作が本文と食い違うときは本文を正にする。
- `shared.css`（色・字・余白のトークン）・`icons.html`（線のアイコン）・`photos.css`（料理の写真）・`page-*.html`・`g-*.html`（画面ごとの切り出し）は、Blade の部品と CSS に移すときの材料。
