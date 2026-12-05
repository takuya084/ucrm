#!/usr/bin/env python3
"""Update the guarded demo, then perform the user's one-time practice reset."""
import argparse
import datetime
import json
import subprocess
import sys
import update

def main(month):
    # Reject invalid input before even preparing an application update.
    if datetime.datetime.strptime(month, '%Y-%m').strftime('%Y-%m') != month:
        raise ValueError('月をYYYY-MMで指定してください。')
    update.main()
    area=update.STATE/'upgrades'/update.STAGE
    done=area/'practice-reset-completed.json'
    started=area/'practice-reset-started.json'
    if done.exists():
        record=update.read(done)
        update.require(record.get('month')==month,'既に別の月で練習を作成済みです。再実行せず結果を共有してください。')
        print('CURRENT: 練習データは作り直し済みです。控えた新しいパスワードでログインしてください。')
        return
    update.require(not started.exists() and not started.is_symlink(),'練習の作り直しの途中記録があります。再実行せず結果を共有してください。')
    update.write(started,{'month':month,'operation':'explicit_practice_reset'})
    source='''require '/demo/bootstrap.php';
$code=\\Illuminate\\Support\\Facades\\Artisan::call('demo:billing-practice',['--month'=>$argv[1],'--reset'=>true]);
echo \\Illuminate\\Support\\Facades\\Artisan::output();exit($code);'''
    print('練習専用データを'+month+'分で作り直します。古い練習は削除せず終了扱いにします。',flush=True)
    result=subprocess.run([*update.DOCKER,'exec','p-u-manual-demo-u-1','php','-d','memory_limit=256M','-r',source,month],capture_output=True,text=True,timeout=300)
    if result.returncode:
        print(result.stdout,end='');print(result.stderr,end='',file=sys.stderr)
        raise RuntimeError('アプリの更新は完了しましたが、練習の作り直しで停止しました。自動再試行はしません。')
    receipt=json.loads(result.stdout.strip())
    update.require(receipt.get('month')==month and isinstance(receipt.get('children'),list) and receipt.get('retired_facility_id') is not None,'練習の作成結果を確認できません。再実行せず結果を共有してください。')
    # Record completion without storing the one-time password in the update logs.
    update.write(done,{k:v for k,v in receipt.items() if k!='password'})
    print('PRACTICE READY: '+month+'分の練習データを作成しました。')
    print('メールアドレス: '+receipt['email'])
    print('新しいパスワード: '+receipt['password'])
    print('パスワードを控え、ログアウト後に練習用アカウントでログインしてください。')

if __name__=='__main__':
    parser=argparse.ArgumentParser()
    parser.add_argument('--month',required=True)
    args=parser.parse_args()
    try:main(args.month)
    except Exception as error:
        print('STOPPED: '+str(error),file=sys.stderr)
        sys.exit(1)
