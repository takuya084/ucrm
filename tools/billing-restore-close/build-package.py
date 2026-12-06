from pathlib import Path
import argparse,hashlib,json,shutil,subprocess,zipfile
parser=argparse.ArgumentParser();parser.add_argument('--output',type=Path,required=True);args=parser.parse_args()
src=Path(__file__).resolve().parents[2]
prior='f2b58a182cf43836e08c08f316f3454ddf70ce00';other='92ddc558d97b7c03bebe594bddf2b8622e035f7a';target='2f35b5cf9ce06ca7d337fdd99e68ab04501929fa'
kit=args.output.resolve()/'ucrm-billing-restore-close-20261207-v1'
assert not kit.exists()
assert not subprocess.check_output(['git','diff',target,'--','app','database','resources','routes','config','lang'],cwd=src)
changes=subprocess.check_output(['git','diff','--name-only',prior,target,'--','app','database','resources','routes','config','lang'],cwd=src).decode().splitlines()
assert set(changes)=={'app/Services/Billing/BillingBoard.php','app/Services/Billing/BillingGuide.php','app/Services/Billing/IssueDefinitions.php','resources/js/Pages/Billing/Board/Index.vue'}
(kit/'u/overlay').mkdir(parents=True)
paths=set()
for base in [prior,other]:
 for row in subprocess.check_output(['git','diff','--name-status',base,target,'--','app','database','resources','routes','config','lang'],cwd=src).decode().splitlines():
  status,name=row.split('\t');assert status in ['A','M'],row;paths.add(name)
for name in sorted(paths):
 p=Path(name);f=src/p;assert f.is_file() and not f.is_symlink(),name
 dest=kit/'u/overlay'/p;dest.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(f,dest)
shutil.copytree(src/'public/build',kit/'u/overlay/public/build')
shutil.copyfile(src/'tools/billing-restore-close/update.py',kit/'update.py')
shutil.copyfile(src/'tools/demo-review/billing-restore-close-maintenance.php',kit/'u/billing-restore-close-maintenance.php')
(kit/'u/Dockerfile').write_text('''ARG BASE_IMAGE
FROM ${BASE_IMAGE}
RUN rm -rf /app/public/build && find /app/bootstrap/cache -maxdepth 1 -type f -name '*.php' -delete
COPY overlay/ /app/
COPY billing-restore-close-maintenance.php /demo/billing-restore-close-maintenance.php
''')
updater=subprocess.check_output(['git','rev-parse','HEAD'],cwd=src).decode().strip()
(kit/'release.json').write_text(json.dumps({'u':target,'updater':updater,'base_u':[prior,other],'prior_design':prior,'application_changes_from_prior_design':changes},indent=2)+'\n')
(kit/'README.txt').write_text('''UCRM 前回の手順付きチュートリアルへ戻し、締めボタンの修正だけを反映

対象：p-u-manual-demo / UCRM f2b58a1 または 92ddc55 / PHP 8.3.37
更新先：2f35b5c
前回の手順付きチュートリアル版 f2b58a1 からのアプリ差分は、締め関連の4ファイルだけです。

Docker Desktopを起動し、このフォルダで python3 update.py を実行します。
対象版の更新完了記録と現在の構成が一致しなければ停止します。
チェックリスト・手順・元のチュートリアルの配置を復元します。
締め開始日の案内と、開始前の主・児童別・一括ボタンの無効化だけを重ねます。

既存の請求・入金・練習データ・ログイン情報・暗号鍵を保持します。
データの作成・リセット、再計算、送付・配布・送信・入金の自動記録は行いません。
DBのマイグレーションやロールバックは行いません。
一時DB上で既存全件・暗号化・外部キー・請求ボードを照合し、一致を確認してから切り替えます。
p-yoyakuの版と設定は保持します。Composer・npm・追加のダウンロードは不要です。

UPDATED が表示されたら、UCRMを Command+Shift+R で再読み込みします。
http://localhost:18082/billing/workflow?month=2026-12
「請求業務のチュートリアル」から、以前の手順とチェックリストを開けます。
12月分の締めは従来どおり2027年1月1日からです。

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
