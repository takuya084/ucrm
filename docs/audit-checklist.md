# 監査指摘事項 対応チェックリスト

監査日: 2026-06-11 / 対応ブランチ: `feature/audit-fixes`

凡例: `[x]` 対応済み / `[ ]` 未対応 / `(済: コミットID)` を完了時に追記

---

## P0: 即時対応（セキュリティ・データ破壊リスク）

- [x] P0-1: 未認証ルートの削除（`/analysis`, `/inertia-test`, `/component-test`, `/inertia/*`）
- [x] P0-2: 出欠一括登録のクロステナントIDOR修正（`BulkStoreUsageRecordRequest` の child_id 施設スコープ）
- [x] P0-3: 受給者証の `external_facility_ids` 施設スコープ修正（Store/Update 両リクエスト）
- [x] P0-4: Yoyaku Webhook の HMAC 認証必須化（フェイルクローズ）
- [x] P0-5: 確定済み請求期間の再計算ガード（確定・送信済みデータの破壊防止）
- [x] P0-6: `barryvdh/laravel-debugbar` を require-dev へ移動（本番デプロイは `composer install --no-dev` を徹底）
- [x] P0-7: `.env.example` の本番向け既定値整備（SESSION_SECURE_COOKIE 等の注意書き）
- [x] P0-8: 【テスト整備中に発見】欠席日にも基本報酬・一般加算が算定される過請求バグを修正
      （BillingCalculationService / ServiceCodeResolver — 欠席日は欠席時対応加算のみ算定）
- [x] P0-9: 【テスト整備中に発見】上限管理計算が常に実行時エラーになるバグを修正
      （CopaymentCapService::calculateCap のクロージャに $certificate が未キャプチャ）

## P1: 〜1ヶ月（法令・基盤リスク）

- [x] P1-1: OpenAI 送信データの仮名化（実名除去）＋ AI 利用同意フラグ（児童単位）
      ※要実行: `php artisan migrate`（Windows/XAMPP側）と `npm run build`。TLS検証無効化（withoutVerifying）も同時に修正
- [x] P1-2: 監査ログ（audit_logs）導入 — 個人情報の閲覧・変更・出力の記録
      ※Eloquentイベント経由のため一括update/deleteは未記録（該当箇所は順次 AuditLog::record() 直接呼び出しを追加）。要 `php artisan migrate`
- [x] P1-3: 請求エンジンのテスト整備（BillingCalculationService 8件・全25件パス）
      ※phpunit を SQLite in-memory 化、doctrine/dbal を Laravel 9 互換の ^3.6 に固定、
      無効化済みの自己登録を前提とした旧 RegistrationTest を現仕様に合わせ更新。
      CopaymentCapService・CSV出力のテストは P2 の方式見直しと併せて追加予定
- [x] P1-4: Laravel 11/12 + PHP 8.3 への移行（Sanctum 含む）
      ※2026-07-12 完了（feature/framework-upgrade）。Laravel 9→10→11→12 を段階移行し
      各段階で全テストパス。Sanctum 4 / Inertia 2（サーバ・クライアント）/ PHPUnit 11。
      composer audit 12件 → 0件。composer platform.php を 8.2.12（XAMPP実機）に固定。
      Carbon 3 の符号付き diff 対応3箇所、latestOfMany の ambiguous カラム修正1箇所。
      主要画面スモークテスト（PageSmokeTest）を追加
- [x] P1-5: 出欠記録の物理削除廃止（SoftDeletes + 請求確定済み月の編集ガード）
      ※出欠一括保存・実績一括更新・Webhook の3経路すべてに適用。要 `php artisan migrate`
      ※2026-06-12 連携実装の総点検で Webhook 経路のガード漏れを検出し修正
      （リプレイ防御・監査ログ・エコーループ防止も併せて対応、YoyakuWebhookTest 9件追加）

## P2: 〜3ヶ月（請求の制度適合 — 完了まで実運用請求は不可）

- [x] P2-1: R6 基本報酬の時間区分対応（support_plans に計画支援時間・5領域を追加、
      conditions.time_category による区分判定をテスト付きで実装）
- [ ] P2-2: R6 加算・減算マスタ刷新 — 仕組みは対応済み（time_category/monthly_limit/rate_based 条件）。
      単位数・サービスコードの実データはこども家庭庁告示・国保中央会の単位数表CSVから取込が必要
      （捏造した単位数で請求しないこと。`billing.settings.service-codes.import` で取込）
- [x] P2-3: 加算の月回数上限制御（conditions.monthly_limit。欠席時対応加算(Ⅰ)に月4回を設定済み）
- [x] P2-4: 欠席時対応の記録テーブル（absence_supports: 連絡日時・対応者・相談援助内容）※入力UIは今後
- [x] P2-5: 処遇改善加算の月次%計算（treatment_improvement_settings × 合計単位数。端数処理は四捨五入
      — 自治体・告示の取扱いを要確認）
- [x] P2-6: 国保連インタフェース仕様準拠CSV — 令和7年4月版インタフェース仕様書に準拠して実装済み（2026-07-05。
      K112/K122/K411/K611。提出前に取込送信システムでの実機検証が必要。docs/nhif-csv-todo.md 参照）
- [x] P2-7: 契約情報テーブル（contracts: 契約支給量・契約開始日・記入欄番号）※入力UIは今後
- [x] P2-8: 就学前無償化（is_free_of_charge → 負担0円）・多子軽減区分・保護者氏名フィールド
- [x] P2-9: 上限管理を管理事業所優先充当方式に変更（config/billing.php で按分方式にも切替可）
- [x] P2-10: 明細書への上限管理結果反映（billing_details に結果コード・管理事業所番号・結果額を同期）

## P3: 〜6ヶ月（実地指導・監査対応）

- [x] P3-1: アセスメント記録（assessments テーブル + モデル）— 入力UI実装済み（2026-07-05: 児童詳細「計画・記録」タブから作成・編集・閲覧）
- [x] P3-2: 個別支援計画プロセス（support_plan_meetings / 承認フロー status・approved_by /
      交付記録 delivered_at）— 入力UI実装済み（2026-07-05: 計画詳細に承認ステップ・担当者会議記録・同意/交付記録）
- [x] P3-3: 保護者同意の電子署名の記録基盤（support_plan_consents: 署名データ・IP・
      文書SHA-256ハッシュ・同意/交付日時）— 同意・交付の記録UI実装済み（2026-07-05。署名パッド取得UIは保護者向け機能として今後）
- [x] P3-4: 虐待防止・身体拘束適正化の記録（prevention_committees / physical_restraint_records）— 入力UI実装済み（2026-07-05: 運営記録ページ。保護者未報告の警告付き）
- [x] P3-5: BCP・安全計画・自己評価結果公表の管理（business_continuity_plans / safety_plans /
      self_evaluations）— 入力UI実装済み（2026-07-05: 運営記録ページ。未策定・未公表の減算警告付き）
- [x] P3-6: 記録の改ざん防止 — 支援記録・モニタリング・個別支援計画をソフトデリート化し
      変更は監査ログに記録。保存期限（retention_until）による自動アーカイブは今後

## P4: 強化

- [x] P4-1: 要配慮個人情報の暗号化 — disability_note / allergy_note / care_note を
      EncryptedOrPlainText キャストで暗号化（平文フォールバック付き）。
      既存データは `php artisan app:encrypt-sensitive-data` で一括暗号化（本番で要実行）
- [x] P4-2: 職員アカウントの2FA — 2026-07-12 完了（feature/two-factor-auth）。
      Fortify を 2FA エンジンとしてのみ導入（自動ルートは無効化、画面は Breeze/Inertia 流儀で自前実装）。
      TOTP（認証アプリ）+ リカバリコード8個。有効化はナビ「アカウントのセキュリティ（2FA）」から
      QR 読み取り→コード確認の任意設定（password.confirm で再認証必須）。
      有効化/無効化/リカバリコード再生成・使用は監査ログに記録。リプレイ防御あり。
      TwoFactorAuthTest 9件で担保・実環境E2E確認済み。要 `php artisan migrate`
- [x] P4-3: 出力ファイルの保持期限付き管理（billing:cleanup-exports を毎日03:30に実行、
      保持日数は BILLING_EXPORT_RETENTION_DAYS で設定。本番サーバーで cron の
      `schedule:run` が動いていることを要確認）
- [ ] P4-4: 同日複数サービス対応 — unique(child_id,date) の変更は出欠保存・Webhook・
      請求計算の updateOrCreate キー全体に波及するため、要件確定後に専用対応
- [x] P4-5: uCRM残骸のルート削除（items/customers/purchases リソース、api/analysis、
      api/searchCustomers）。コントローラ/ページ/モデル本体のファイル削除は任意の後続作業
- [x] P4-6: セキュリティヘッダ（X-Frame-Options/nosniff/Referrer-Policy/HSTS）。
      CSP は Vite ビルドとの調整が必要なため未設定
- [ ] P4-7: facility スコープのグローバルスコープ化 — 全クエリの挙動が変わる
      大規模リファクタのため専用ブランチで実施（現状は各コントローラの手動チェックで担保、
      P0-2/P0-3 で漏れは修正済み）

## 2026-12-01 請求・受給者証の追加保護

- [x] 入金済み請求書を保持した再計算と、再生成前後の金額・行数の監査記録
- [x] 未来の受給者証登録で旧証を一括失効させず、期間の重複を明示エラーにする
- [x] 証の変更はモデルイベントで監査し、併用先の変更と確認署名の互換更新も追記記録
- [x] 確定済み請求の上限管理金額・差し戻し・PDF属性の変更を防止

## 2026-12-02 受給者証と既存の管理結果の保持

- [x] 請求明細が参照する受給者証の削除拒否と、過去月の再出力根拠の保持
- [x] 入金済み調整額の条件付き保持と、算定元変更時の全体取消
- [x] 現在・指定利用日・請求月の証の選択と、更新済み期限アラートの整理

### 2026-12-02 請求ボード

- [x] 児童・利用月単位の照合、保留理由の暗号化と監査、確定済み児童の保護。
- [x] 提出バッチの対象固定と改変検出、追加提出による既存ZIPの上書き防止。
- [x] 一括配布の実際の日付・外部の受付結果・保護者と国保連の入金を分離。
- [x] 旧版の承認根拠の引継ぎ。配布・送信・受領の架空の完了記録を作らない。

## 請求ボードUX（フェーズ1）

- 表示・案内の修正範囲と検証項目：`docs/billing-board-ux-phase1.md`。1-3は利用者確認により既存条件を維持し、回帰テストを追加。制度の判定・確定済み金額・入金履歴は変更しない。
- 全PHPテストおよびPC／スマートフォンの画面テストの結果は、フェーズ1 PRの検証欄で確認する。

## 請求ボードUX（フェーズ2）

- 2-1〜2-3の説明辞書・診断と表示の分離・網羅検証：`docs/billing-board-ux-phase2.md`。
- 制度判定・警告レベル・入金と確定の保護・施設分離を維持。新しい完了状態の自動記録、既存データ更新、DB変更は行わない。
- 全PHP・PC／スマートフォンの結果はフェーズ2 PRの検証欄で確認する。

## 請求ボードUX（フェーズ3）

- 3-1〜3-4の修正先・判断記録・元データを保持した保護者請求の訂正：`docs/billing-board-ux-phase3.md`。
- 訂正履歴は暗号化・追記専用。元請求・元入金を上書きせず、外部の送付・入金・返金を推測で完了しない。
- 配置判断は理由・担当者・日時と照合根拠を残し、元データ変更時に再確認。記録と取消を監査する。算定額・加減算の自動変更はしない。

- [x] 請求ボードの締め開始日を明示し、開始前の主ボタン・児童別・一括の締め操作を無効化。サーバーの期限判定・請求額・元データは変更しない。

- [x] PR #75の手順付きチュートリアル画面を復元し、同版からのアプリ差分を締め開始日の案内・ボタン修正だけに限定。練習リセットや既存DB変更は実行しない。

## 国保連請求データの正確性（2026-12 外部調査対応）

対応表と根拠：`docs/nhif-spec-mapping.md`。PRはフェーズごとに分割（すべてDraft・未マージ）。

- [x] フェーズ1: 公式仕様（事業所編 令和7年4月版・10月版、令和8年4月13日事務連絡）の確認と再現テスト（`tests/Feature/Billing/NhifClaimBasisTest.php`）
- [x] フェーズ2: 明細書の契約情報・日数情報をサービス提供月で決定。上限額管理結果票の受給者証を月で決定。対象なしの結果票をZIPに入れない
- [x] フェーズ3: 契約情報・決定サービスコードの必須化（受給者証の画面で入力）。確定時点の根拠を追記保存し、確定済みの再出力に使う
- [x] フェーズ4: 全基本報酬・加算・減算と実績記録票の対応表・整合性（実施記録のない加算が毎日付く設定は停止。記録欄の追加は未対応）
- [x] フェーズ5: 請求確定前チェック・確定時の再検証・CSV読み直しによる最終照合（一致しなければZIPを作らない）
- [x] フェーズ6: 上限管理結果票の修正・取消（作成・送付・受付・審査の記録から作成区分を決定。結果が分からない場合は作らない）
- [ ] フェーズ7: 複数児童の上限管理結果票（K421）
  - [x] 調査と設計案: `docs/nhif-k421-research.md`（出典・パターン1〜16・自治体差・判断事項）
  - [x] 同じ保護者の児童がいる場合に出力前の確認で注意（`nhif_cap_household_check`。出力は止めない）
  - [ ] 実装（世帯の登録・世帯の上限額管理・K421出力・提出先の設定）— 判断事項の確認待ち
- [x] フェーズ8: 正式様式の帳票（プレビュー・PDF・印刷）— 様式第一・第二・様式3/5・様式第18号を電子請求データから作成（`docs/nhif-spec-mapping.md` 6章）。既存の独自様式PDFは「確認用」と表示
  - [ ] 様式との細部（枠・行数）を実際の様式と並べて目視確認
  - [ ] 様式第19号（複数児童）は K421 の実装と合わせて対応
- [ ] フェーズ9: 全体回帰・取込送信システムでの実機検証
  - [x] 全体回帰（2026-12-21: Laravel 610件・JavaScript 51件・ブラウザー 234件。隔離プレビューで実績の締めから確定・提出用データの作成まで操作）
  - [ ] 取込送信システムでの実機確認 — 手順: `docs/nhif-real-system-verification.md`
