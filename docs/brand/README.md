# ひるたすのロゴ（simple-3・D-71）

弁当箱（緑の枠・白いごはんと梅・黄の区画）と、下に 2 本の箸。ユーザーが 2026-12-09 に決めた（A-1 から右の区画を黄 1 つにした案）。

## ファイル

| ファイル | 中身 | 使う所 |
|---|---|---|
| `logo-mark.svg` | マークだけ（箱＋箸・透明の地） | 札・資料 |
| `logo-full.svg` | マーク＋「ひるたす」・466×160 の枠（読みの「ヒルタス」は D-112 で外した） | 札・資料 |
| `logo-mono.svg` | `logo-full.svg` の白黒（#1a1a1a だけ） | 白黒で刷る札 |
| `public/images/logo-compact.svg` | 小さい箱（箸なし）＋「ひるたす」・224×64 の枠 | お客さんのメニュー（G-01）の上（`.g-brand`・D-72）・トップ・お店と運営のログイン・運営の左のバー（どれも `width="112" height="32"`）・QR の札（`width="140" height="40"`）・チラシ（`public/css/flyer.css` で高さ 20mm と 13mm） |
| `icon.svg` | 512 の正方形・クリーム色の地にマーク | ホーム画面のアイコンの元 |
| `public/favicon.svg` | 32 の枠の小さい箱（箸なし） | タブのアイコンと `favicon.ico` の元 |

`public/` の PNG と ICO は、上の SVG を Chromium でその大きさに描いて作った（縮めずに描く）。

- `public/favicon.ico`: `public/favicon.svg` を 16・32・48px で描いて 1 つにまとめた物
- `public/apple-touch-icon.png`（180px）・`public/icons/icon-192.png`・`public/icons/icon-512.png`: `icon.svg`

## 決まり

- 色: 緑 #115a36・赤 #b3261e・黄 #f2b705・白 #ffffff・字 #1a1a1a・地 #f7f6f3。
- 字は Zen Maru Gothic 700（SIL Open Font License）を形（パス）に直してある。フォントを読まなくても同じ形で出る。
- `icon.svg` の中身は、真ん中から半径 0.4（丸く切る端末の安全な円）の中に入れてある。`site.webmanifest` で `maskable` にも使う。
- 16〜48px では箸が潰れるので、タブのアイコンと上のバーは箸なしの小さい箱を使う。
- 商標は未確認。
