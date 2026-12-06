#!/usr/bin/env python3
"""Install closing-date guidance while preserving every existing database record."""
import copy
import hashlib
import json
import os
from pathlib import Path
import subprocess
import sys
import time
import urllib.request

HERE=Path(__file__).resolve().parent
STATE=Path.home()/'projects/openclaw-data/workspace/p-yoyaku/manual-demo/.runtime'
DOCKER=['docker','--context','desktop-linux']
PROJECT='p-u-manual-demo'
STAGE='billing-close-guide-20261206-v1'
BASE_U='f2b58a182cf43836e08c08f316f3454ddf70ce00'
P_VERSION='e94b0d63ba630a4afca6ffea89a7140ef72c0b9d'
U_VERSIONS=['e4cc815bff87386b202adfa1759848cc2dc612b9','a6bef416630ef87078830f7b2f9aa89b9c57922f','0977c03af4373773b55aaa1da0d5e978f9eb1fc3','50d09fcec9b7e1324ed7ebc2042f0fd2e5ff970f','ac67c28d428c0319c6d9464e4681b64b3ff5743c','d2031f5605ed2ce45534d7d08895783651201ee1','385c3f71ab7ba8c555f2b7c91782d5bd854d0a13','c1c4d5e8c30b7fcc457a86c2946d18707abd0b1f','85d6e0a74b6cc408bdb01a665092298a952485ca','dfcfd63125c080ccb21ca22029233d1d18924a24','8ecfb4da637e1166d7b92ae54c43b7e84d14450f','2eea35f54478b36b0533929794434efdd9643c47']
SERVICES=['p','u','gateway','p-worker','u-worker']

def require(ok,message):
    if not ok:raise RuntimeError(message)

def read(path):
    require(path.is_file() and not path.is_symlink(),'通常ファイルを確認できません: '+str(path))
    return json.loads(path.read_text())

def digest(path):return hashlib.sha256(path.read_bytes()).hexdigest()

def write(path,value):
    with path.open('x') as stream:
        os.chmod(path,0o600);json.dump(value,stream,ensure_ascii=False,indent=2);stream.write('\n')

def run(*args,log=None,input=None):
    result=subprocess.run(args,text=True,input=input,capture_output=True,timeout=300)
    if log:
        with log.open('a') as stream:os.chmod(log,0o600);stream.write(result.stdout);stream.write(result.stderr)
    if result.returncode:
        detail=next((s[:300] for s in result.stderr.splitlines() if s.startswith('FAIL:')),'終了コード '+str(result.returncode))
        raise RuntimeError('処理で停止しました（'+(log.name if log else 'Docker')+'）: '+detail)
    return result.stdout

def compose(path,*args,**kwargs):return run(*DOCKER,'compose','-p',PROJECT,'-f',str(path),*args,**kwargs)

def payload():
    manifest=read(HERE/'files.sha256.json')
    for path in HERE.rglob('*'):
        rel=path.relative_to(HERE)
        if '__pycache__' in rel.parts or path.name=='.DS_Store' or path.name.startswith('._'):continue
        require(not path.is_symlink(),'更新ファイル内のリンクは使用できません。')
        if path.is_file():require(str(rel) in manifest or str(rel)=='files.sha256.json','想定外の更新ファイルがあります。')
    for name,value in manifest.items():
        path=HERE/name
        require(not Path(name).is_absolute() and '..' not in Path(name).parts and path.is_file() and not path.is_symlink() and digest(path)==value,'更新ファイルが一致しません: '+name)

def check_image(image,expected):
    hashes={str(f.relative_to(HERE/'u/overlay')):digest(f) for f in (HERE/'u/overlay').rglob('*') if f.is_file()} if expected=='new' else {}
    source="""<?php
try {
 if(PHP_VERSION!=='8.3.37'||@file_get_contents('/opt/manual-demo-marker')!=='local-manual-demo-v1'||is_file('/app/.env')||!is_file('/opt/runtime-security/data-check.php'))throw new RuntimeException('Expected guarded PHP 8.3.37 demo.');
 foreach(json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR) as $path=>$hash)if(is_link('/app/'.$path)||!is_file('/app/'.$path)||hash_file('sha256','/app/'.$path)!==$hash)throw new RuntimeException('Application file differs: '.$path);
 echo json_encode(['php'=>PHP_VERSION,'files'=>true]);
}catch(Throwable $error){fwrite(STDERR,'FAIL: '.$error->getMessage());exit(1);}
"""
    if expected=='new':
        source=source.replace(' foreach(json_decode'," if(is_file('/app/database/migrations/2026_12_06_000001_add_billing_practice_checks_to_users.php'))throw new RuntimeException('Reverted migration remains in application image.');\n foreach(json_decode")
        source=source.replace(' foreach(json_decode'," $loader=require '/app/vendor/autoload.php';$loader->setClassMapAuthoritative(false);if(!class_exists('App\\Services\\RecipientCertificateSelection')||!class_exists('App\\Eloquent\\Relations\\CurrentRecipientCertificate')||!class_exists('App\\Services\\Billing\\BillingPractice'))throw new RuntimeException('Application class loading failed.');\n foreach(json_decode")
    # Stream hashes through stdin so a complete application overlay does not exceed argv limits.
    return json.loads(run(*DOCKER,'run','--rm','-i','--pull','never','--network','none','--read-only','--cap-drop','ALL','--security-opt','no-new-privileges:true','--memory','256m','--entrypoint','php',image,'-r',source.removeprefix('<?php'),input=json.dumps(hashes)))

def preflight(profile):
    require(STATE.resolve()==STATE.absolute() and profile.get('name')==PROJECT,'標準のデモ構成ではありません。')
    versions=read(STATE/'versions.json')
    require(versions.get('p')==P_VERSION and versions.get('u') == BASE_U,'対象のアプリ版ではありません。')
    receipt='billing-tutorial-20261206-v1'
    done=read(STATE/'upgrades'/receipt/'completed.json')
    require(digest(STATE/'compose.json')==done['compose_sha256'] and done.get('u')==BASE_U,'直前の更新完了記録と現在の構成が一致しません。')
    for name in ['privacy-update-in-progress','review-samples-in-progress','print-pdf-update-in-progress','php-runtime-update-in-progress','attendance-time-update-in-progress','billing-time-update-in-progress','guardian-print-update-in-progress','billing-workflow-update-in-progress','time-input-update-in-progress','billing-guide-update-in-progress','monthly-review-update-in-progress','billing-recalc-update-in-progress','operation-guide-update-in-progress','billing-protection-update-in-progress','certificate-continuity-update-in-progress','billing-board-update-in-progress','billing-ux-update-in-progress','billing-tutorial-update-in-progress','billing-close-guide-update-in-progress']:
        require(not (STATE/name).exists() and not (STATE/name).is_symlink(),'別の更新の途中記録があります: '+name)
    items=json.loads(run(*DOCKER,'inspect',*[PROJECT+'-'+name+'-1' for name in SERVICES]));require(len(items)==5,'対象コンテナが揃っていません。')
    running=[]
    for item,name in zip(items,SERVICES):
        labels=item['Config'].get('Labels') or {};status=item['State']
        require(labels.get('com.docker.compose.project')==PROJECT and labels.get('com.docker.compose.service')==name and labels.get('com.docker.compose.project.config_files')==str(STATE/'compose.json'),'対象コンテナの所属が一致しません。')
        clean=name.endswith('-worker') and status['Status']=='exited' and status.get('ExitCode')==0 and not status.get('OOMKilled') and not status.get('Error')
        require(clean or item['Config']['Image']==profile['services'][name]['image'],'起動中の版が一致しません。')
        require(status['Status']=='running' or clean,'コンテナの状態を確認してください: '+name)
        require(item['HostConfig']['ReadonlyRootfs'] and not any(m['Type']=='bind' for m in item['Mounts']),'保存設定が対象デモと異なります。')
        if name!='gateway':
            mounts=[m for m in item['Mounts'] if m['Destination']=='/data']
            require(len(mounts)==1 and mounts[0]['Type']=='volume' and mounts[0]['Name']==PROJECT+'_private_'+name[0]+'-data-20261127-v1','対象DBが一致しません。')
        if status['Status']=='running':running.append(name)
    for kind in ['p','u']:
        service=profile['services'][kind]
        info=json.loads(run(*DOCKER,'image','inspect',service['image']))[0]
        require(info['Id']==items[SERVICES.index(kind)]['Image'],'既存イメージのタグが変わっています。')
        for name in [kind,kind+'-worker','init-'+kind]:require(profile['services'][name]['image']==service['image'] and profile['services'][name]['environment']['APP_KEY']==service['environment']['APP_KEY'],'サービスの版・鍵が一致しません。')
    check_image(profile['services']['u']['image'],'old')
    return running,versions

def candidate(profile,image):
    fresh=copy.deepcopy(profile)
    for name in ['u','u-worker','init-u']:fresh['services'][name]['image']=image
    return fresh

def verify(path,area):
    reports={}
    for kind in ['p','u']:
        source="$runtimePhase='verify';require '/opt/runtime-security/data-check.php';"
        reports[kind]=json.loads(compose(path,'exec','-T',kind,'php','-r',source,log=area/('verify-'+kind+'.log')))
        require(reports[kind].get('php')=='8.3.37' and reports[kind].get('encrypted') is True,'暗号化とPHP版の確認に失敗しました。')
    return reports

def maintenance(path,phase,area):
    return json.loads(compose(path,'run','--rm','-T','--no-deps','--pull','never','init-u','php','-d','memory_limit=128M','/demo/billing-close-guide-maintenance.php',phase,log=area/(phase+'.log')))

def health():
    opener=urllib.request.build_opener(urllib.request.ProxyHandler({}))
    for port in [18081,18082]:
        for attempt in range(20):
            try:
                with opener.open('http://127.0.0.1:'+str(port)+'/demo-health',timeout=2) as response:
                    if json.load(response)=={'demo':True}:break
            except (OSError,ValueError):pass
            time.sleep(1)
        else:raise RuntimeError('アプリの起動を確認できません。')

def swap(area,prefix,profile,versions):
    for name,value in [('compose',profile),('versions',versions)]:
        path=area/(prefix+'-'+name+'.json');write(path,value);path.replace(STATE/(name+'.json'))

def start(path,area,running):
    compose(path,'up','-d','--no-deps','--no-build','--pull','never','p','u',log=area/'docker.log')
    reports=verify(path,area)
    compose(path,'up','-d','--no-deps','--no-build','--pull','never','--force-recreate','gateway',log=area/'docker.log');health()
    workers=[name for name in running if name.endswith('-worker')]
    if workers:compose(path,'up','-d','--no-deps','--no-build','--pull','never',*workers,log=area/'docker.log')
    return reports

def main():
    payload();release=read(HERE/'release.json');after={'p':P_VERSION,'u':release['u']}
    area=STATE/'upgrades'/STAGE;path=STATE/'compose.json';lock=STATE/'billing-close-guide-update-in-progress'
    image='manual-demo-u:billing-close-guide-'+release['u'][:7]
    if (area/'completed.json').is_file():
        done=read(area/'completed.json');require(digest(path)==done['compose_sha256'] and read(STATE/'versions.json')==after and not lock.exists(),'完了記録と現在の設定が一致しません。')
        check_image(read(path)['services']['u']['image'],'new');verify(path,area);health();print('CURRENT: 締め開始日の案内は適用済みです。');return
    print('1/3 現在のPHP・アプリ版・設定を確認しています。',flush=True)
    require(not area.exists() and not area.is_symlink(),'この更新の途中記録があります。再実行せず結果を共有してください。')
    profile=read(path);running,before_versions=preflight(profile);area.mkdir(mode=0o700)
    with lock.open('x') as stream:os.chmod(lock,0o600);stream.write(STAGE)
    stopped=False;committing=False;prepared=None
    try:
        write(area/'before-compose.json',profile);write(area/'before-versions.json',before_versions)
        print('2/3 データ・入金・暗号鍵の保護を保持した請求ボードを、オフラインで準備します。',flush=True)
        run(*DOCKER,'build','--pull=false','--network','none','--build-arg','BASE_IMAGE='+profile['services']['u']['image'],'-t',image,'-f',str(HERE/'u/Dockerfile'),str(HERE/'u'),log=area/'build.log')
        check_image(image,'new');fresh=candidate(profile,image);prepared=area/'prepared-compose.json';write(prepared,fresh);compose(prepared,'config','-q')
        require(read(path)==profile and read(STATE/'versions.json')==before_versions,'準備中に設定が変わりました。')
        print('3/3 一時DBで既存データの一致と締め開始日の案内を確認して切り替えます。',flush=True)
        stopped=True;compose(path,'stop','--timeout','45',*SERVICES,log=area/'docker.log')
        staged=maintenance(prepared,'prepare',area)
        require(staged.get('records_preserved') is True and staged.get('encrypted') is True,'既存データの保持を確認できません。')
        committing=True;maintenance(prepared,'commit',area)
        schema_check=maintenance(prepared,'check',area)
        require(schema_check.get('encrypted') is True and isinstance(schema_check.get('workflow_events'),int) and isinstance(schema_check.get('child_cases'),int),'請求業務の保存状態を確認できません。')
        swap(area,'activated',fresh,after)
        reports=start(path,area,running)
        write(area/'completed.json',{'version':STAGE,'u':release['u'],'php':'8.3.37','compose_sha256':digest(path),'checks':reports,'schema':staged})
        lock.unlink();print('UPDATED: 締め開始日の案内とボタンを更新しました。')
        print('PHP 8.3.37・入力済みデータ・暗号鍵・請求と印刷の修正を保持しました。')
        print('Command+Shift+Rで再読み込みし、12月分の請求ボードで「2027年1月1日から実績を締められます」の案内を確認してください。')
    except BaseException as error:
        returned=not stopped
        try:
            if stopped:
                compose(path,'stop','--timeout','45',*SERVICES,log=area/'docker.log')
                if committing:maintenance(prepared,'undo',area)
                swap(area,'restored',profile,before_versions);start(path,area,running);returned=True
        except BaseException as recovery:print('元の構成への復帰も停止しました: '+str(recovery),file=sys.stderr)
        try:write(area/'stopped.json',{'error':type(error).__name__,'returned_to_previous_configuration':returned,'database_restored':returned})
        except BaseException as record_error:print('停止記録を保存できません: '+type(record_error).__name__,file=sys.stderr)
        print('STOPPED: 自動再試行はしません。ログ末尾を共有してください: '+str(area),file=sys.stderr);raise

if __name__=='__main__':
    try:main()
    except Exception as error:print('ERROR: '+str(error),file=sys.stderr);sys.exit(1)
