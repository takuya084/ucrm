from pathlib import Path
import argparse,hashlib,json,shutil,subprocess,zipfile
parser=argparse.ArgumentParser();parser.add_argument('--output',type=Path,required=True);args=parser.parse_args()
src=Path(__file__).resolve().parents[2]
base='f2b58a182cf43836e08c08f316f3454ddf70ce00';target='92ddc558d97b7c03bebe594bddf2b8622e035f7a'
kit=args.output.resolve()/'ucrm-billing-close-guide-20261206-v1'
assert not kit.exists()
assert not subprocess.check_output(['git','diff',target,'--','app','database','resources','routes','config','lang'],cwd=src)
(kit/'u/overlay').mkdir(parents=True)
removed=[]
for row in subprocess.check_output(['git','diff','--name-status',base,target,'--','app','database','resources','routes','config','lang'],cwd=src).decode().splitlines():
    status,name=row.split('\t');p=Path(name)
    if status=='D':removed.append(name);continue
    f=src/p;assert f.is_file() and not f.is_symlink(),name
    dest=kit/'u/overlay'/p;dest.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(f,dest)
assert removed==['database/migrations/2026_12_06_000001_add_billing_practice_checks_to_users.php']
shutil.copytree(src/'public/build',kit/'u/overlay/public/build')
shutil.copyfile(src/'tools/billing-close-guide/update.py',kit/'update.py')
shutil.copyfile(src/'tools/demo-review/billing-close-guide-maintenance.php',kit/'u/billing-close-guide-maintenance.php')
(kit/'u/Dockerfile').write_text('''ARG BASE_IMAGE
FROM ${BASE_IMAGE}
RUN rm -rf /app/public/build && rm -f /app/database/migrations/2026_12_06_000001_add_billing_practice_checks_to_users.php && find /app/bootstrap/cache -maxdepth 1 -type f -name '*.php' -delete
COPY overlay/ /app/
COPY billing-close-guide-maintenance.php /demo/billing-close-guide-maintenance.php
''')
updater=subprocess.check_output(['git','rev-parse','HEAD'],cwd=src).decode().strip()
(kit/'release.json').write_text(json.dumps({'u':target,'updater':updater,'base_u':base,'removed_application_files':removed},indent=2)+'\n')
(kit/'README.txt').write_text('''UCRM 実績の締め開始日・ボタンのMac更新

対象：p-u-manual-demo / UCRM f2b58a1（前回のチュートリアル更新済み）/ PHP 8.3.37
更新先：92ddc55（PR #77のマージ済みmain）

Docker Desktopを起動し、このフォルダで python3 update.py を実行します。
既存のデモ以外の構成や、対象と違うアプリ版では更新せず停止します。
一時DBで既存データ全件・暗号化・外部キー・請求ボードを確認してから切り替えます。
請求・入金・練習データ・ログイン情報・暗号鍵とp-yoyakuの設定を保持します。
練習データの作成やリセット、再計算、送付・配布・入金の自動記録は行いません。
DBのマイグレーションやロールバックは行いません。既存の項目や値は残します。
アプリはPR #76によるチュートリアル取り消しを維持した版になります。
Composer・npm・追加のダウンロードは不要です。

UPDATED が表示されたら、UCRMを Command+Shift+R で再読み込みします。
http://localhost:18082/billing/workflow?month=2026-12
12月分には「2027年1月1日から実績を締められます」と表示され、主・児童別・一括の締めボタンが開始日まで無効になります。
締め開始日の判定は従来のままです。今すぐ最後まで練習するには終了済みの月の練習データが必要です。
この更新では今の12月の練習データを作り直しません。

停止した場合は再実行せず、末尾のエラー部分を共有してください。
パスワード・暗号鍵・DBの共有は不要です。
''')
manifest={str(p.relative_to(kit)):hashlib.sha256(p.read_bytes()).hexdigest() for p in sorted(kit.rglob('*')) if p.is_file()}
(kit/'files.sha256.json').write_text(json.dumps(manifest,ensure_ascii=False,indent=2)+'\n')
archive=kit.parent/(kit.name+'.zip')
with zipfile.ZipFile(archive,'x',zipfile.ZIP_DEFLATED,compresslevel=9) as z:
    for p in sorted(kit.rglob('*')):
        if p.is_file():z.write(p,p.relative_to(kit.parent))
print(json.dumps({'zip':str(archive),'bytes':archive.stat().st_size,'files':len(manifest),'sha256':hashlib.sha256(archive.read_bytes()).hexdigest()}))
