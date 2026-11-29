# 進み

作る順番は設計書 §17。ここは済んだ物と残りだけを書く。直すのは `doc-keeper`。

## M0 土台

| 項目 | 状態 | PR |
|---|---|---|
| サーバーの条件の確かめ（C-1〜C-16） | 一部済み。残りは C-3（国外からの SSH）・C-5（cron）・C-8（Webhook と WAF）・C-10・C-11・C-16・C-15 の TXT と MX（`docs/ops/server-check.md`） | #1 |
| 設計書・CLAUDE.md | 済み（D-38〜D-40 と 7 割への削りは #6） | #1・#6 |
| Laravel 13 の雛形・手元の Docker・Pint／Larastan／Pest | 済み | #2 |
| CI（gitleaks → Pint → Larastan → Pest・MySQL 8.4） | 済み | #3 |
| Claude Code の hook | 済み | #4 |
| Support: PII の暗号・トークン・本番の起動の確かめ・守りのヘッダ・HTTPS への転送 | 済み | #5 |
| 監査の表・心拍・`/health`・定期実行 | 作っている | — |
| メール（Resend・キュー）・レート制限 | 作っている | — |
| デプロイの手順・env の台帳（`docs/ops/env.md`） | 作っている | — |
| 本番: `.env`・最初のデプロイ・cron・外形監視・Resend | まだ（どれもユーザーの承認が要る） | — |

## M1〜M7

まだ。
