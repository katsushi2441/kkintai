# Kurage Kintai (kkintai)

Kurage 勤怠システム。入口のタブレット/PCのブラウザで**顔打刻**(出勤/退勤/休憩)→写真証跡→管理画面で台帳・月次集計・**給与ソフト向けCSV**。1ファイルPHP+SQLite、レンタルサーバーで動きます。

- デモ: https://proto.exbridge.jp/kkintai/
- 顔照合は**サーバーの決定的なコードが正**(ブラウザは特徴量を計算するだけ・照合失敗は名前タップにフォールバック)
- **打刻は丸めない**(生データ)。修正はすべて管理者操作として監査ログに記録
- 顔特徴データは個人識別符号として扱い、**本人同意の記録と削除機能**を実装
- 顔認識はface-api.js(MIT)+モデル同梱。カメラAPIの仕様上**HTTPS必須**

## 設置

1. `public/` の中身(kkintai.php・kkintai_config.php.example・kkintai_assets/・kkintai_data/)をサーバーへ
2. `kkintai_config.php.example` を `kkintai_config.php` にコピーし、管理者パスワードと打刻端末トークンを設定
3. 管理画面にログイン→社員追加→(同意を得て)顔登録→タブレットでキオスクURLを開く

要件: PHP 7.0+ / pdo_sqlite / gd。データと証跡写真は `kkintai_data/` に保存(このフォルダごとバックアップ)。

## AI（MCP）からの窓口（2026-12-03）

Claude Code・Claude Desktop・Codex などの AI から、勤怠を**読むだけ**で扱えます。

- **できること**：社員の一覧（顔の特徴データは渡さない）、期間の打刻、月の集計、気になる点（打刻漏れ・長い残業・遅刻）、監査ログを見る
- **できないこと**：打刻の追加・修正・削除、顔の登録・削除。関門（`kk_can`）の `ai` は `read` だけ
- **使い方の例**：「今月の打刻漏れと、2時間以上の残業の日を一覧にして」（給与の締めの前の確認）
- **記録**：AI の呼び出しは監査ログに `actor=ai` で残る

1. サーバー側：`kkintai_config.php` に `define('KKINTAI_API_TOKEN', '…');`（空なら閉じている）
2. 手元の PC：`public/kkintai_mcp.php` を置いて登録する（PHP と curl が要る）

```bash
claude mcp add kkintai \
  -e KKINTAI_URL=https://example.co.jp/kintai/kkintai.php \
  -e KKINTAI_TOKEN=（サーバーに入れた合言葉） \
  -e KKINTAI_AGENT=Claude \
  -- php /path/to/kkintai_mcp.php
```

道具：`kk_employees`・`kk_punches`・`kk_month_summary`・`kk_issues`・`kk_audit`

## 開発

```
php scripts/check_kkintai.php   # 自己テスト38件(関門・顔照合・集計をカメラなしで機械検証)
```

構築・運用の詳しい手順書(顔認証の注意点・しきい値調整・給与ソフト連携・カスタマイズ用AIプロンプト)は有償で提供しています: [Kurage App Store](https://kappstore.exbridge.jp/) / [解説と入手先](https://kurage.exbridge.jp/itemlist.php)

© EXBRIDGE, Inc. / MIT License (face-api.js and models are MIT by their respective authors)
