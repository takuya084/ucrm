import copy,importlib.util,json,tempfile,unittest
from pathlib import Path
from unittest.mock import patch
p=Path(__file__).with_name('update.py');s=importlib.util.spec_from_file_location('updater',p);m=importlib.util.module_from_spec(s);s.loader.exec_module(m)
class Tests(unittest.TestCase):
 def test_candidate_only_changes_u_image(self):
  profile={'services':{k:{'image':k,'environment':{'APP_KEY':'retain-'+k},'tmpfs':['/app/storage:size=256m'],'volumes':['db:/data']} for k in ['p','u','u-worker','init-u','p-worker','gateway']},'volumes':{'db':{'name':'original'}}};before=copy.deepcopy(profile);after=m.candidate(profile,'new-u')
  for k in ['u','u-worker','init-u']:self.assertEqual(after['services'][k]['image'],'new-u');after['services'][k]['image']=before['services'][k]['image']
  self.assertEqual(after,before);self.assertEqual(profile,before)
 def scenario(self,failure=None,current=False,clipboard=True,rules=False,guardian=False,workflow=False,time_picker=False,guide=False,monthly_review=False,recalculation=False,operation_guide=False,billing_protection=False,continuity=False):
  t=tempfile.TemporaryDirectory();self.addCleanup(t.cleanup);root=Path(t.name);state=root/'state';(state/'upgrades').mkdir(parents=True);kit=root/'kit';kit.mkdir()
  profile={'services':{k:{'image':'original-'+k} for k in ['p','u','gateway','p-worker','u-worker','init-u']}};before={'p':m.P_VERSION,'u':m.U_VERSIONS[11 if continuity else (10 if billing_protection else (9 if operation_guide else (8 if recalculation else (7 if monthly_review else (6 if guide else (5 if time_picker else (4 if workflow else (3 if guardian else (2 if rules else int(clipboard))))))))))]};release={'u':'b'*40}
  (kit/'release.json').write_text(json.dumps(release));(state/'compose.json').write_text(json.dumps(profile));(state/'versions.json').write_text(json.dumps({'p':m.P_VERSION,**release} if current else before));area=state/'upgrades'/m.STAGE
  if current:area.mkdir();m.write(area/'completed.json',{'compose_sha256':m.digest(state/'compose.json'),'u':m.BASE_U})
  events=[]
  def run(*args,**kw):
   events.append(('run',*args))
   if failure=='build':raise RuntimeError('injected build failure')
   return ''
  def compose(path,*args,**kw):events.append(('compose',*args));return ''
  def verify(path,area):
   events.append(('verify',))
   if failure=='verify' and events.count(('verify',))==1:raise RuntimeError('injected verify failure')
   return {'php':'8.3.37'}
  def maintenance(path,phase,area):
   events.append(('maintenance',phase))
   if failure==phase:raise RuntimeError('injected '+phase+' failure')
   return {'encrypted':True,'records_preserved':True,'workflow_events':0,'child_cases':0}
  with patch.multiple(m,STATE=state,HERE=kit),patch.object(m,'payload'),patch.object(m,'preflight',return_value=(['p','u','gateway','p-worker'],before)),patch.object(m,'run',side_effect=run),patch.object(m,'compose',side_effect=compose),patch.object(m,'check_image'),patch.object(m,'verify',side_effect=verify),patch.object(m,'maintenance',side_effect=maintenance),patch.object(m,'health'):
   if failure:
    with self.assertRaises(RuntimeError):m.main()
    self.assertEqual(json.loads((state/'compose.json').read_text()),profile);self.assertEqual(json.loads((state/'versions.json').read_text()),before)
   else:m.main()
  return events,state
 def test_build_failure_never_stops_demo(self):
  events,_=self.scenario('build');self.assertFalse(any(e[0]=='compose' and 'stop' in e for e in events))
 def test_prepare_failure_keeps_original_database_and_configuration(self):
  events,_=self.scenario('prepare');self.assertNotIn(('maintenance','undo'),events)
 def test_commit_failure_attempts_database_restore(self):
  events,_=self.scenario('commit');self.assertIn(('maintenance','undo'),events)
 def test_live_failure_restores_database_and_configuration(self):
  events,state=self.scenario('verify');self.assertIn(('maintenance','undo'),events);self.assertTrue(json.loads((state/'upgrades'/m.STAGE/'stopped.json').read_text())['database_restored'])
 def test_schema_commits_before_live_checks_and_gateway(self):
  events,_=self.scenario();self.assertLess(events.index(('maintenance','prepare')),events.index(('maintenance','commit')));self.assertLess(events.index(('maintenance','commit')),events.index(('verify',)))
  self.assertLess(events.index(('verify',)),next(i for i,e in enumerate(events) if '--force-recreate' in e))
  workers=[e for e in events if e[0]=='compose' and 'up' in e and 'p-worker' in e];self.assertEqual(len(workers),1);self.assertNotIn('u-worker',workers[0])
 def test_current_never_migrates_or_restarts(self):
  events,_=self.scenario(current=True);self.assertEqual(events,[('verify',)])
 def test_clean_exited_workers_may_retain_the_previous_image_but_running_workers_must_match(self):
  t=tempfile.TemporaryDirectory();self.addCleanup(t.cleanup);state=Path(t.name);(state/'upgrades/billing-close-guide-20261206-v1').mkdir(parents=True)
  profile={'name':m.PROJECT,'services':{}}
  for k in ['p','u']:
   for name in [k,k+'-worker','init-'+k]:profile['services'][name]={'image':'image-'+k,'environment':{'APP_KEY':'test-key-'+k}}
  profile['services']['gateway']={'image':'gateway'}
  (state/'compose.json').write_text(json.dumps(profile));(state/'versions.json').write_text(json.dumps({'p':m.P_VERSION,'u':m.BASE_U}))
  m.write(state/'upgrades/billing-close-guide-20261206-v1/completed.json',{'compose_sha256':m.digest(state/'compose.json'),'u':m.BASE_U})
  items=[]
  for name in m.SERVICES:
   worker=name.endswith('-worker');kind=name[0]
   items.append({'Config':{'Image':'old-worker' if worker else profile['services'][name]['image'],'Labels':{'com.docker.compose.project':m.PROJECT,'com.docker.compose.service':name,'com.docker.compose.project.config_files':str(state/'compose.json')}},'State':{'Status':'exited' if worker else 'running','ExitCode':0,'OOMKilled':False,'Error':''},'HostConfig':{'ReadonlyRootfs':True},'Mounts':[] if name=='gateway' else [{'Type':'volume','Destination':'/data','Name':m.PROJECT+'_private_'+kind+'-data-20261127-v1'}],'Image':'id-'+kind})
  def run(*args,**kwargs):return json.dumps([{'Id':'id-'+args[-1][-1]}]) if 'image' in args else json.dumps(items)
  with patch.object(m,'STATE',state),patch.object(m,'run',side_effect=run),patch.object(m,'check_image'):
   self.assertEqual(m.preflight(profile)[0],['p','u','gateway'])
   for version,receipt in m.BASE_RECEIPTS.items():
    receipt_dir=state/'upgrades'/receipt;receipt_dir.mkdir(exist_ok=True)
    (state/'versions.json').write_text(json.dumps({'p':m.P_VERSION,'u':version}))
    done=receipt_dir/'completed.json'
    if done.exists():done.unlink()
    m.write(done,{'compose_sha256':m.digest(state/'compose.json'),'u':version})
    self.assertEqual(m.preflight(profile)[0],['p','u','gateway'])
   items[-1]['State']['Status']='running'
   with self.assertRaises(RuntimeError):m.preflight(profile)
 def test_prior_clipboard_update_is_optional(self):
  events,state=self.scenario(clipboard=False);self.assertTrue((state/'upgrades'/m.STAGE/'completed.json').is_file())
 def test_billing_rules_already_applied_still_adds_workflow_schema(self):
  events,state=self.scenario(rules=True)
  self.assertIn(('maintenance','prepare'),events);self.assertIn(('maintenance','commit'),events)
  self.assertTrue((state/'upgrades'/m.STAGE/'completed.json').is_file())
 def test_existing_rules_failure_also_restores_database(self):
  events,state=self.scenario(failure='verify',rules=True)
  self.assertIn(('maintenance','undo'),events)
  self.assertTrue(json.loads((state/'upgrades'/m.STAGE/'stopped.json').read_text())['returned_to_previous_configuration'])
def _guardian_stage(self):
 events,state=self.scenario(guardian=True)
 self.assertIn(('maintenance','prepare'),events);self.assertIn(('maintenance','commit'),events)
Tests.test_guardian_print_stage_also_gets_workflow_schema=_guardian_stage
def _check_failure(self):
 events,state=self.scenario(failure='check')
 self.assertIn(('maintenance','undo'),events)
 self.assertTrue(json.loads((state/'upgrades'/m.STAGE/'stopped.json').read_text())['database_restored'])
Tests.test_post_commit_schema_check_failure_restores_database=_check_failure
def _workflow_no_migration(self):
 events,state=self.scenario(workflow=True)
 self.assertIn(('maintenance','prepare'),events);self.assertIn(('maintenance','commit'),events);self.assertIn(('maintenance','check'),events)
Tests.test_current_workflow_needs_no_database_modification=_workflow_no_migration
def _workflow_failure_no_undo(self):
 events,state=self.scenario(workflow=True,failure='verify')
 self.assertIn(('maintenance','undo'),events)
 self.assertTrue(json.loads((state/'upgrades'/m.STAGE/'stopped.json').read_text())['database_restored'])
Tests.test_current_workflow_live_failure_restores_configuration_only=_workflow_failure_no_undo
def _time_picker_current(self):
 events,state=self.scenario(time_picker=True)
 self.assertIn(('maintenance','prepare'),events);self.assertIn(('maintenance','commit'),events);self.assertIn(('maintenance','check'),events)
Tests.test_time_picker_version_preserves_database=_time_picker_current
def _time_picker_failure(self):
 events,state=self.scenario(time_picker=True,failure='verify')
 self.assertIn(('maintenance','undo'),events)
 self.assertTrue(json.loads((state/'upgrades'/m.STAGE/'stopped.json').read_text())['database_restored'])
Tests.test_time_picker_version_failure_restores_configuration=_time_picker_failure
def _guide_current(self):
 events,state=self.scenario(guide=True)
 self.assertIn(('maintenance','prepare'),events);self.assertIn(('maintenance','commit'),events);self.assertIn(('maintenance','check'),events)
Tests.test_latest_guide_version_preserves_database=_guide_current
def _guide_failure(self):
 events,state=self.scenario(guide=True,failure='verify')
 self.assertIn(('maintenance','undo'),events)
 self.assertTrue(json.loads((state/'upgrades'/m.STAGE/'stopped.json').read_text())['returned_to_previous_configuration'])
Tests.test_latest_guide_failure_restores_configuration=_guide_failure
def _monthly_current(self):
 events,state=self.scenario(monthly_review=True)
 self.assertIn(('maintenance','prepare'),events);self.assertIn(('maintenance','commit'),events);self.assertIn(('maintenance','check'),events)
Tests.test_current_monthly_review_keeps_database_untouched=_monthly_current
def _monthly_failure(self):
 events,state=self.scenario(monthly_review=True,failure='verify')
 self.assertIn(('maintenance','undo'),events)
 self.assertTrue(json.loads((state/'upgrades'/m.STAGE/'stopped.json').read_text())['returned_to_previous_configuration'])
Tests.test_current_monthly_review_failure_restores_configuration=_monthly_failure
def _recalculation_current(self):
 events,state=self.scenario(recalculation=True)
 self.assertIn(('maintenance','prepare'),events);self.assertIn(('maintenance','commit'),events);self.assertIn(('maintenance','check'),events)
Tests.test_recalculation_release_keeps_database_untouched=_recalculation_current
def _recalculation_failure(self):
 events,state=self.scenario(recalculation=True,failure='verify')
 self.assertIn(('maintenance','undo'),events)
 self.assertTrue(json.loads((state/'upgrades'/m.STAGE/'stopped.json').read_text())['returned_to_previous_configuration'])
Tests.test_recalculation_release_failure_restores_configuration=_recalculation_failure
def _guide_current(self):
 events,state=self.scenario(operation_guide=True)
 self.assertIn(('maintenance','prepare'),events);self.assertIn(('maintenance','commit'),events);self.assertIn(('maintenance','check'),events)
Tests.test_operation_guide_release_keeps_database_untouched=_guide_current
def _guide_failure(self):
 events,state=self.scenario(operation_guide=True,failure='verify')
 self.assertIn(('maintenance','undo'),events)
 self.assertTrue(json.loads((state/'upgrades'/m.STAGE/'stopped.json').read_text())['returned_to_previous_configuration'])
Tests.test_operation_guide_release_failure_restores_configuration=_guide_failure
def _protection_current(self):
 events,state=self.scenario(billing_protection=True)
 self.assertIn(('maintenance','prepare'),events);self.assertIn(('maintenance','commit'),events);self.assertIn(('maintenance','check'),events)
Tests.test_billing_protection_release_keeps_database_untouched=_protection_current
def _protection_failure(self):
 events,state=self.scenario(billing_protection=True,failure='verify')
 self.assertIn(('maintenance','undo'),events)
 self.assertTrue(json.loads((state/'upgrades'/m.STAGE/'stopped.json').read_text())['returned_to_previous_configuration'])
Tests.test_billing_protection_release_failure_restores_configuration=_protection_failure
def _continuity_upgrade(self):
 events,state=self.scenario(continuity=True)
 self.assertIn(('maintenance','prepare'),events);self.assertIn(('maintenance','commit'),events)
 self.assertTrue((state/'upgrades'/m.STAGE/'completed.json').is_file())
Tests.test_continuity_release_adds_child_case_schema=_continuity_upgrade
def _continuity_rollback(self):
 events,state=self.scenario(continuity=True,failure='verify')
 self.assertIn(('maintenance','undo'),events)
 self.assertTrue(json.loads((state/'upgrades'/m.STAGE/'stopped.json').read_text())['database_restored'])
Tests.test_continuity_release_restores_database_on_failure=_continuity_rollback

def _wrong_version(self):
 with tempfile.TemporaryDirectory() as tmp:
  state=Path(tmp);(state/'versions.json').write_text(json.dumps({'p':m.P_VERSION,'u':'0'*40}))
  with patch.object(m,'STATE',state),patch.object(m,'run') as run:
   with self.assertRaisesRegex(RuntimeError,'対象のアプリ版'):m.preflight({'name':m.PROJECT})
   run.assert_not_called()
Tests.test_wrong_source_version_stops_before_docker=_wrong_version

def _stream_hashes(self):
 with tempfile.TemporaryDirectory() as tmp:
  root=Path(tmp);(root/'u/overlay').mkdir(parents=True);(root/'u/overlay/probe.php').write_text('<?php echo 1;')
  with patch.object(m,'HERE',root),patch.object(m,'run',return_value='{"php":"8.3.37","files":true}') as run:
   m.check_image('fixture-image','new')
   self.assertIn('-i',run.call_args.args)
   self.assertEqual(json.loads(run.call_args.kwargs['input']),{'probe.php':m.digest(root/'u/overlay/probe.php')})
Tests.test_overlay_hashes_use_stdin_instead_of_an_oversized_argument=_stream_hashes

def _payload_rejects_corruption_before_docker(self):
 import hashlib
 with tempfile.TemporaryDirectory() as tmp:
  root=Path(tmp);payload=root/'update.py';payload.write_text('original')
  (root/'files.sha256.json').write_text(json.dumps({'update.py':hashlib.sha256(payload.read_bytes()).hexdigest()}))
  with patch.object(m,'HERE',root),patch.object(m,'run') as run:
   m.payload();payload.write_text('corrupted')
   with self.assertRaisesRegex(RuntimeError,'更新ファイルが一致'):m.payload()
   run.assert_not_called()
Tests.test_corrupted_payload_stops_before_docker=_payload_rejects_corruption_before_docker

def _missing_receipt_stops_before_docker(self):
 with tempfile.TemporaryDirectory() as tmp:
  state=Path(tmp);(state/'versions.json').write_text(json.dumps({'p':m.P_VERSION,'u':m.BASE_U}))
  with patch.object(m,'STATE',state),patch.object(m,'run') as run:
   with self.assertRaisesRegex(RuntimeError,'通常ファイル'):m.preflight({'name':m.PROJECT})
   run.assert_not_called()
Tests.test_missing_tutorial_receipt_stops_before_docker=_missing_receipt_stops_before_docker

unittest.main()
