# uCRM — 放課後等デイサービス・児童発達支援 業務支援システム

Laravel 12 + Inertia 2 (Vue 3) + MySQL。利用児童・出欠・送迎・個別支援計画・国保連請求を扱う。
児童の障害情報・医療情報など**要配慮個人情報を扱うシステム**であることを常に前提にすること。

## 開発環境の注意（WSL + XAMPP）

- コードは `/mnt/c/xampp/htdocs/laravel/laravel_uCRM`（Windows 側の XAMPP で稼働）
- WSL 側 PHP は 8.4 で **pdo_mysql なし** → `php artisan migrate` 等の DB 操作は **Windows/XAMPP 側で実行**
- composer の `platform.php` は **8.2.12（XAMPP実機）に固定済み** — WSL(8.4)で解決しても本番非互換の依存が入らない。外さないこと
- テストは SQLite in-memory で動く: `php artisan test`（DB 不要・WSL で実行可）
- `latestOfMany` 系リレーションに select でカラム制限する場合は必ずテーブル名で修飾する（集計サブクエリと JOIN され ambiguous になる）
- ファイルは CRLF 改行。perl/sed での一括置換は `\r?\n` を考慮すること

## 監査対応（2026-06 実施）

- 監査レポート対応のチェックリスト: **`docs/audit-checklist.md`** — 項目を対応したら必ずチェックを更新する
- 残項目と前提資料:
  - フレームワーク更新（P1-4）は **2026-07-12 完了**（Laravel 12 / Inertia 2 / 脆弱性勧告 0件。`feature/framework-upgrade`）
  - 国保連CSV準拠対応: `docs/nhif-csv-todo.md`（残タスク=取込送信システムでの実機検証等）
  - サービスコード・単位数は捏造禁止。こども家庭庁告示の単位数表から取込むこと

## デプロイ時の必須作業（このコミット群を本番反映する際）

1. `php artisan migrate`（Windows/XAMPP 側で実行）。請求ボード初回反映時は続けて `php artisan billing:upgrade-board`（既存根拠の追記引継ぎ。再計算・配布記録の作成なし）
   国保連の明細書根拠（2026-12）反映時: 各受給者証の「支給決定の区分」と事業者記入欄（契約内容）を原本から入力するまで、その児童の請求データは作成されない。
   以前に確定した請求を再出力する場合だけ `php artisan billing:record-claim-basis {事業所ID} {月} --child=ID` で表示・照合し、一致すれば `--apply`（自動・一括では記録しない）
2. `php artisan app:encrypt-sensitive-data` — 既存の児童要配慮情報（障がい・アレルギー・配慮事項）の平文を暗号化
3. `npm run build` — フロント変更（児童フォームの AI 同意チェックボックス等）の反映
4. 本番は `composer install --no-dev`（debugbar を含めないこと）
5. cron で `php artisan schedule:run` が毎分動いていることを確認（請求出力ファイルの保持期限削除が日次実行される）
6. `.env` 本番設定: `APP_DEBUG=false` / `SESSION_SECURE_COOKIE=true` / Webhook を使う施設は `yoyaku_webhook_secret` 必須（未設定施設は受信拒否される）

## 実装上の決まりごと

- **テナント分離**: クエリ・バリデーションは必ず `facilityId()` でスコープする。FormRequest の `exists` は
  `Rule::exists(...)->where('facility_id', ...)` を使う（過去に IDOR があった: P0-2/P0-3）
- **請求データの保護**: 確定済み（confirmed/submitted/completed）の請求期間は再計算・出欠変更不可。
  `BillingPeriod::isLocked()` でガードする
- **記録の削除**: 出欠・支援記録・モニタリング・個別支援計画は物理削除禁止（SoftDeletes。保存義務対象）
- **監査ログ**: 個人情報を扱うモデルには `\App\Models\Concerns\Auditable` を付与。
  クエリビルダの一括 update/delete はイベントが発火しないため `AuditLog::record()` を直接呼ぶ
- **外部AI**: 児童の実名を外部 API に送らない（OpenAiService は仮名化済み）。
  AI 下書きは `ai_draft_consented_at`（保護者同意）必須
- **加算・制度**: 報酬単価・加算要件は推測で実装しない。告示・留意事項通知・自治体ルールを確認し、
  不明な点は条件 JSON（time_category / monthly_limit / rate_based 等）の設定で吸収する
- **月次請求の入口**: `/billing/workflow` の「請求ボード」（`BillingBoard`）。児童・利用月単位で進行を計算し、主ボタンはサーバーで決定する。
  `BillingChildCase` は保留理由・照合根拠・確定・外部で起きた出来事のみ保存。表示の進行状態を手入力させない。
  提出バッチは対象児童を固定し、3種類のCSVを同じ集合から生成。確定済み児童の再計算は禁止。保留児童だけ追加可能。
  `BILLING_WORKFLOW_REQUIRED` は明示的な施設運用設定（既定 true）。記録の有無によって検証方針を暗黙に切り替えない。
  対象月の初期値は前月（`BillingMonth::resolve($request, true)`）。
- **2FA**: Fortify は 2FA エンジンのみ（`Fortify::ignoreRoutes()` 済み・ルートは routes/auth.php に自前定義）。
  ログイン分岐は `LoginRequest::authenticateOrGetTwoFactorUser()`。Fortify の他機能を有効化しないこと

## テスト

- `php artisan test` — 全テスト（件数は実行結果で確認）。請求エンジンは `tests/Feature/Billing/` にあり、
  請求ロジックを触ったら必ず実行・追加する
- 主要画面の 200 確認は `tests/Feature/PageSmokeTest.php`。画面を追加したらここにパスを足す

## 請求ボードの説明文

- ボード・書類記録フォーム・入金記録確認の説明は `BillingGuide`、問題の4点と予防は `IssueCatalog`（データは `IssueDefinitions`）を使う。Vueに説明文を直接追加しない。
- 診断コード・具体値と、人向けの文章を分離する。コード・内部ID・SQL・暗号文を画面文言に埋め込まない。
- 説明辞書から算定条件・停止条件を決めない。既存の照合キーや算定用の識別文字列は表示文言と独立させる。
- 流れの地図・カレンダーの判定は `BillingFlow`（行の state → 段階の対応は `ROW_STAGE`）。画面は `flow_stage`・`child_ids` で絞り込むだけにする。カレンダーの日付は `config/billing_workflow.php` の値だけを使い、設定のない日付（国保連の入金日など）は作らない。
- 用語集は `BillingGuide.glossary`、操作後の案内（L2）は `actions.*.done` と `BillingGuide::afterAction()`。説明の量（詳しく／簡潔）は `users.billing_guide_detail` に本人の設定として保存する。

## 請求業務のチュートリアル（フェーズ6）

- チュートリアルの文言・手順は `BillingPractice`（`docs/billing-training.md` と一致をテストで確認）。シナリオを変えたら両方を更新する。
- 手順（`steps`）に書く画面の表示・ボタン名・絞り込みは、実際の請求ボードと一致させる。`BillingPracticeTest` の通しテストが手順の順番どおりに状態名・絞り込みを確認しているので、画面の文言や状態を変えたら手順とテストも直す。
- 練習データは `php artisan demo:billing-practice` で**オフラインのデモ環境だけ**に作る（`BillingPracticeData`。ShiftDemoData と同じガード）。本番では動かさない。サービスコードは作らず、マスタ未読込なら停止する。やり直しは `--reset`（古い練習用の事業所とアカウントは削除せず終了扱いにして、新しく作る）。
- 「請求業務のチュートリアル」（`/billing/my-experience`・`BillingExperience`）は本人専用。利用者IDを受け取るルート・管理者向けの一覧・出力を作らない。保存してよいのは本人が入れる「この操作を覚えた」のチェック（`users.billing_practice_checks`）だけで、本番で対応した場面は既存の監査ログ・操作記録からその場で集計する。点数・順位・達成率・比較・誤りややり直しの回数を表示しない。

## 国保連の明細書根拠

- 契約情報・日数情報・受給者証は `Nhif\NhifClaimBasis` で対象月から決める。確定時に `nhif_claim_bases`（追記専用・暗号化）へ保存し、確定済みの再出力は保存した根拠だけを使う。現在の契約・受給者証から確定済みの請求を作り直さない。
- 決定サービスコードは受給者証の「支給決定の区分」（`config/nhif.php` は仕様書の一覧）。推測で補完しない。仕様の対応表は `docs/nhif-spec-mapping.md`。
- 国の様式の帳票（`Nhif\OfficialForms`）は電子請求データ（CSV）を読み直して作る。帳票のために金額・日数・コードを別に計算しない。独自の様式を国の様式と称しない（既存の独自PDFは「確認用」と表示）。

## 保護者への訂正と配置の判断

- 保護者請求の訂正は `GuardianInvoiceCorrection` と暗号化された追記専用 `GuardianInvoiceCorrectionEvent` を使用する。元の請求書・入金は上書きしない。訂正後の負担額は計算エラーの照合根拠から検証する。
- 案内、実際の入金／返金、照合完了を自動で作成しない。誤入力の訂正は元の記録を残す。保護者への訂正完了を国保連への手続き完了と混同しない。
- 配置の判断は `BillingNoticeReview`。元の判定は維持し、理由付きの判断記録を元データと照合する。確認中は解決扱いにしない。判断記録で加算・減算を適用しない。
