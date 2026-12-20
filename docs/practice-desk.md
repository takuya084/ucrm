# 請求実践演習　設計調査と判断
調査日 2026年12月20日。比較元 844e57f。以下の記号を教材台帳に対応付ける。公開事例は発生頻度を表さない。

## 既存機能と追加範囲
|通常の実装|既存教材|拡張と新設|未確認・将来の提案|
|---|---|---|---|
|BillingTimeAssessment、TransportBillingReconciliation、BillingReductionReview|基本・出欠、証・支給量|時点別送迎、証の更新額、欠席、加減算根拠|実績・請求・送迎記録の変更点を同じ日付で比較する履歴を検討|
|CopaymentCapService、InterofficeBillingReview、一覧表・結果票PDF|管理側／関係側|訂正前後、未受領と空欄、連絡と受領、請求への波及|事業所別の訂正版受領証跡と相手側の審査状態の一元把握を検討|
|BillingPreflight、BillingExportBundleService、NhifCsvExportService|提出、普段の月|選択・取込・照会・取下げの模擬端末を追加|電子請求受付側の実状態は自動取得しない。実装には権限と送信控えの管理設計が必要|
|ErrorClaimService、GuardianInvoiceCorrection、BillingNoticeReview|月遅れ、返戻、過誤、保護者請求、給付入金、代理受領通知、入金後訂正|再請求忘れ、通常／同月、追加請求、入金差異|自治体別締切の根拠・有効期間と差額残高の管理は別途設計|
|BillingBoard、BillingWorkflow|15単元30事例98操作、2人と8人の担当|既存の操作を残し、月をまたぐ案件と期限、回答待ちを追加|施設横断の情報取得や実連絡は行わない|

既存単元は practice-navigation-work.csv、担当演習は PracticeOffice で定義。状態は同じ個人別演習記録の新しいキーに限定する。演習外の修正は別途承認を要する。P-YOYAKUで確認した全身のアプリアイコンには顔の単体素材と再配布許諾を確認できず、結果の短文を案内役とする。画像、ロゴ、実システムの画面は転用しない。

## 根拠・適用範囲
|記号|公開元|版・参照箇所|適用する判断と限界|
|---|---|---|---|
|国|[こども家庭庁 通所給付決定事務](https://www.cfa.go.jp/assets/contents/node/basic_page/field_ref_resources/b27810b0-7802-444c-a95d-22841bdf3eca/94eecc1f/20260423_policies_shougaijishien_shisaku_jimushori_yoryo_54.pdf#page=62)|令和8年春公開分 p.58–62 上限管理事務・結果票|一覧表依頼の要否を判断。関係事業者から一覧表を受け、管理者から結果票を返す。|
|様|[こども家庭庁 様式集](https://www.cfa.go.jp/policies/shougaijishien/shisaku/jimushori_yoryo)|通所・様式18、19、20（閲覧時）|結果票、複数児童用、一覧表の区別。|
|法|[障害児通所給付費等の請求に関する内閣府令](https://www.mhlw.go.jp/web/t_doc?dataId=82aa8475&dataType=0&pageNo=1)|第2条と附則の請求書類・例外|電子請求と紙の名称・例外を区別。|
|電|[厚労省 IF一覧](https://www.mhlw.go.jp/content/12200000/0510005.pdf#page=62)|令和6年改定資料 p.62 事業所等・障害児支援|K11のK112・K122、K41のK411、K61のK611。対象は現行UCRMで使う組。|
|改|[厚労省 IF改定](https://www.mhlw.go.jp/stf/seisakunitsuite/bunya/0000174643_00025.html)|令和8年6月施行分 掲載項目（2）（3）|この掲載分は都道府県編。実データの全項目・桁・コードの現行適合を保証しない。|
|取|[新潟県国保連 取込送信システム操作マニュアル](https://niigata-kokuho.or.jp/kiji003561/3_561_up_35zqywbk.pdf#page=54)|公開版 第5章 pp.54付近以降|請求情報取込／送信、送信履歴。教材は独自UI。|
|照|[宮崎県国保連 電子請求受付システム事業所編](https://www.kokuhoren-miyazaki.or.jp/support/docs/eInvoicing_03.pdf#page=7)|公開版 pp.7、50、54|状況照会と請求取下げ依頼は別。受付中で対象を照合した事例に限定。|
|撤|[徳島県国保連 インターネット請求](https://www.tokushima-kokuhoren.or.jp/file/attachment/1715.pdf#page=17)|公開版 p.17付近 請求取下げ依頼|依頼後の受理・不受理を確認。|
|中|[国保中央会 請求事務ハンドブック](https://cdn.jshien.e-seikyuu.jp/jiritsu/202510001/faq/%E8%AB%8B%E6%B1%82%E4%BA%8B%E5%8B%99%E3%83%8F%E3%83%B3%E3%83%89%E3%83%96%E3%83%83%E3%82%AF_2024%E5%B9%B45%E6%9C%88%E7%89%88.pdf#page=25)|2024年5月版 p.25付近|請求審査と通知を照合する教材。|
|千|[千葉県国保連 障害者総合支援事業者](https://kokuhoren-chiba.or.jp/nursing/kaigo06.html)|公開ページ冒頭|受付は毎月1〜10日との案内。過誤の期限や取消可能時刻に流用しない。|
|市|[市原市 障害児通所サービス申請書類一覧](https://www.city.ichihara.lg.jp/kenko/shogaisha/1004873/1004874/1004878.html)|公開検索結果（本文取得制限あり）|通所の過誤・取下げ期限と同月運用は確証なし。支給決定市に照会。|
|審|[千葉市 事業者説明会](https://www.city.chiba.jp/hokenfukushi/koreishogai/shogaifukushi/documents/3-1-1_2.pdf#page=1)|2025年3月21日 資料1「請求審査について」|台帳との不整合等がエラーになる。一次の点検だけで審査完了にしない。|
|富|[富津市 過誤申立](https://www.city.futtsu.lg.jp/0000008129.html)|2025年8月15日 過誤申立の概要・提出|月末までの提出で翌月報告に間に合うとの案内。|
|再|[富山市 過誤申立・返戻理由](https://www.city.toyama.lg.jp/kosodate/kosodate/1016589/1019383.html)|市の掲載例 事例1以降・提出期限|毎月10日まで。通常過誤は後月以降の再請求又は再請求なし。同月過誤は同時処理。|
|重|[札幌市 集団指導](https://www.city.sapporo.jp/documents/192303/shiryou-2017-2-1.pdf#page=23)|2017年資料 p.23 同一日の重複請求|基本報酬同士と他所での欠席加算の例。過去例から異なるサービスの併算定可否を一般化しない。|
|送|[札幌市 指導事例](https://www.city.sapporo.jp/documents/192303/zikaitei.pdf#page=5)|公開資料 p.5 送迎加算|送迎の区間・記録を片道ごとに照合。教材単価を制度単価として扱わない。|
|時|[こども家庭庁 報酬改定Q&A](https://www.cfa.go.jp/assets/contents/node/basic_page/field_ref_resources/253aba4f-3ce0-4aa1-a777-3d42440f1ca2/6fe0de86/20240401_policies_shougaijishien_shisaku_hoshukaitei_17.pdf#page=7)|令和6年4月版 問2・3|計画時間と来退所、実支援の根拠を区別。|

## 資料と電子情報
|資料と作成者|元資料と照合|適用・訂正の影響|
|---|---|---|
|障害児通所給付費・入所給付費等請求書　請求事業所|市町村別に明細の件数・額を集計|請求時 K11 内 K112。明細訂正後に再集計|
|同明細書　請求事業所|証、実績、費用額と負担額から児童別給付額|請求時 K11 内 K122。結果票と一致させる|
|サービス提供実績記録票　提供事業所|日別原簿、時間、送迎を実績・算定回数と突合|本例の通所 K61 内 K611。日別訂正後に再照合|
|利用者負担上限額管理結果票　管理事業所|証・一覧表から配分し関係事業所と確認|管理対象の管理側 K41 内 K411。影響する明細と再照合|
|利用者負担額一覧表　関係事業所|自所の算定額から管理者へ必要時に提出|事業所間資料。K41の代用不可|

PDF・印刷物は照合用。電子情報の区分と物理ファイル数は別。実際の送信可否、様式改訂、対象サービスの例外や自治体の指示は、利用月の正式版で確認する。教材は架空の通知と金額による抜粋。地域ごとの運用と教材内の日付、照会回答、単価・配分例を制度の一律ルールにしない。
